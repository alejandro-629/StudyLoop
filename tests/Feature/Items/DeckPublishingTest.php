<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\DeckNotPublishable;
use App\Actions\Decks\DeckUnchanged;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Actions\Items\UpdateItem;
use App\Enums\CohortRole;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Items\ImmutableDeckVersion;
use App\Support\Items\PublishedDecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

function shortItem(User $author, Course $course, string $prompt, array $extra = []): Item
{
    return app(CreateItem::class)->handle($author, $course, ItemType::ShortAnswer, ['prompt' => $prompt, 'accepted_answers' => ['ETag'], ...$extra]);
}

it('publishes a deck as an immutable snapshot and marks the items published', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $first = shortItem($instructor, $course, 'Which header carries a validator?', ['source' => spanOf($version, 'Validators', 'An ETag lets a cache revalidate.')]);
    $second = app(CreateItem::class)->handle($instructor, $course, ItemType::Cloze, ['prompt' => 'The {{no-store}} directive forbids caching.']);

    $deck = app(CreateDeck::class)->handle($instructor, $cohort, ' Week 1 ');
    app(SetDeckItems::class)->handle($deck, [$second->id, $first->id]);

    $published = app(PublishDeck::class)->handle($instructor, $deck);

    expect($deck->title)->toBe('Week 1')
        ->and($published->version)->toBe(1)
        ->and($published->item_count)->toBe(2)
        ->and(array_column($published->items, 'item_id'))->toBe([$second->id, $first->id])
        ->and($published->items[1]['source'])->toMatchArray(['section_id' => $first->source_section_id, 'hash' => $first->span_hash])
        ->and($published->items[0]['answer'])->toBe(['blanks' => [['no-store']]])
        ->and($first->refresh()->status)->toBe(ItemStatus::Published)
        ->and($second->refresh()->status)->toBe(ItemStatus::Published);

    expect(fn () => $published->update(['item_count' => 0]))->toThrow(ImmutableDeckVersion::class)
        ->and(fn () => $published->delete())->toThrow(ImmutableDeckVersion::class);
});

it('refuses to republish unchanged content', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [shortItem($instructor, $course, 'Q1')->id]);
    app(PublishDeck::class)->handle($instructor, $deck);

    expect(fn () => app(PublishDeck::class)->handle($instructor, $deck))->toThrow(DeckUnchanged::class)
        ->and(DeckVersion::query()->count())->toBe(1);
});

it('keeps the published snapshot when an item is edited, until the deck is published again', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $item = shortItem($instructor, $course, 'Original prompt');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$item->id]);
    $v1 = app(PublishDeck::class)->handle($instructor, $deck);

    $edited = app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'Edited prompt', 'accepted_answers' => ['ETag']]);

    expect($edited->status)->toBe(ItemStatus::Draft)
        ->and($v1->refresh()->items[0]['prompt'])->toBe('Original prompt')
        ->and(PublishedDecks::forMember($learner, $cohort)->sole()->itemsForLearner()[0]['prompt'])->toBe('Original prompt');

    $v2 = app(PublishDeck::class)->handle($instructor, $deck);

    expect($v2->version)->toBe(2)
        ->and($v2->items[0])->toMatchArray(['prompt' => 'Edited prompt', 'item_version' => 2])
        ->and($v1->refresh()->items[0]['prompt'])->toBe('Original prompt')
        ->and(PublishedDecks::forMember($learner, $cohort)->sole()->version)->toBe(2);
});

it('refuses empty decks, retired items and drifted sources', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');

    expect(fn () => app(PublishDeck::class)->handle($instructor, $deck))->toThrow(DeckNotPublishable::class);

    $version = readyMaterial($instructor, $course);
    $cited = shortItem($instructor, $course, 'Cited', ['source' => spanOf($version, 'Validators', 'ETag')]);
    $retired = shortItem($instructor, $course, 'Retired soon');
    app(SetDeckItems::class)->handle($deck, [$cited->id, $retired->id]);

    Item::query()->whereKey($retired->id)->update(['status' => ItemStatus::Retired->value]);
    Item::query()->whereKey($cited->id)->update(['span_end' => $cited->span_end + 1]);

    try {
        app(PublishDeck::class)->handle($instructor, $deck);
        $this->fail('Expected the deck to be refused.');
    } catch (DeckNotPublishable $exception) {
        expect($exception->problems)->toBe([$cited->id => 'source_changed', $retired->id => 'retired']);
    }

    expect(DeckVersion::query()->count())->toBe(0)
        ->and($cited->refresh()->status)->toBe(ItemStatus::Draft);
});

it('detects a section edited behind the item’s back', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $cited = shortItem($instructor, $course, 'Cited', ['source' => spanOf($version, 'Validators', 'ETag')]);
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$cited->id]);

    SourceSection::query()->whereKey($cited->source_section_id)->update(['text_hash' => str_repeat('a', 64)]);

    expect(fn () => app(PublishDeck::class)->handle($instructor, $deck))->toThrow(DeckNotPublishable::class);
});

it('only accepts the course’s own live items in a deck', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort, 'organization' => $organization] = cohortWithStaff();
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    $foreign = shortItem($instructor, Course::factory()->for($organization)->create(), 'Other course');
    $own = shortItem($instructor, $course, 'Own');
    $retired = shortItem($instructor, $course, 'Retired');
    Item::query()->whereKey($retired->id)->update(['status' => ItemStatus::Retired->value]);

    expect(fn () => app(SetDeckItems::class)->handle($deck, [$own->id, $foreign->id]))->toThrow(ValidationException::class)
        ->and(fn () => app(SetDeckItems::class)->handle($deck, [$own->id, $retired->id]))->toThrow(ValidationException::class)
        ->and(fn () => app(SetDeckItems::class)->handle($deck, [$own->id, $own->id]))->toThrow(ValidationException::class)
        ->and($deck->items()->count())->toBe(0);

    app(SetDeckItems::class)->handle($deck, [$own->id]);
    expect($deck->items()->pluck('items.id')->all())->toBe([$own->id]);
});

it('requires deck titles to be unique per cohort', function (): void {
    ['instructor' => $instructor, 'cohort' => $cohort, 'course' => $course] = cohortWithStaff();
    app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');

    expect(fn () => app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1'))->toThrow(ValidationException::class)
        ->and(fn () => app(CreateDeck::class)->handle($instructor, $cohort, '   '))->toThrow(ValidationException::class);

    $otherCohort = Cohort::factory()->for($course)->create();
    expect(app(CreateDeck::class)->handle($instructor, $otherCohort, 'Week 1')->cohort_id)->toBe($otherCohort->id);
});

it('shows learners only their cohort’s latest published versions without answer keys', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $otherCohort = Cohort::factory()->for($course)->create();
    $outsider = User::factory()->create();
    $otherCohort->members()->attach($outsider, ['role' => CohortRole::Learner->value]);

    $cloze = app(CreateItem::class)->handle($instructor, $course, ItemType::Cloze, ['prompt' => 'The {{no-store}} directive forbids caching.']);
    $mc = app(CreateItem::class)->handle($instructor, $course, ItemType::MultipleChoice, ['prompt' => 'Pick', 'choices' => ['a', 'b'], 'correct_choice' => 1]);
    shortItem($instructor, $course, 'Never published');

    $published = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($published, [$cloze->id, $mc->id]);
    app(PublishDeck::class)->handle($instructor, $published);
    app(CreateDeck::class)->handle($instructor, $cohort, 'Unpublished');

    $visible = PublishedDecks::forMember($learner, $cohort);

    expect($visible)->toHaveCount(1)
        ->and($visible->sole()->itemsForLearner())->toBe([
            ['item_id' => $cloze->id, 'item_version' => 1, 'type' => 'cloze', 'prompt' => 'The _____ directive forbids caching.', 'choices' => null],
            ['item_id' => $mc->id, 'item_version' => 1, 'type' => 'multiple_choice', 'prompt' => 'Pick', 'choices' => ['a', 'b']],
        ])
        ->and(PublishedDecks::forMember($outsider, $cohort))->toHaveCount(0)
        ->and(PublishedDecks::forMember($outsider, $otherCohort))->toHaveCount(0);
});

it('lets only admins and the cohort’s instructors manage decks', function (): void {
    ['admin' => $admin, 'instructor' => $instructor, 'ta' => $ta, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    ['admin' => $otherAdmin, 'instructor' => $otherInstructor] = cohortWithStaff();

    expect($admin->can('manageDecks', $cohort))->toBeTrue()
        ->and($instructor->can('manageDecks', $cohort))->toBeTrue()
        ->and($ta->can('manageDecks', $cohort))->toBeFalse()
        ->and($learner->can('manageDecks', $cohort))->toBeFalse()
        ->and($learner->can('viewPublishedDecks', $cohort))->toBeTrue()
        ->and($otherAdmin->can('viewPublishedDecks', $cohort))->toBeFalse()
        ->and($otherInstructor->can('manageDecks', $cohort))->toBeFalse();
});
