<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Actions\Items\UpdateItem;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Livewire\Decks\DeckBuilder;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Deck;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

function bankItem(User $author, Course $course, string $prompt, string $answer = 'ETag'): Item
{
    return app(CreateItem::class)->handle($author, $course, ItemType::ShortAnswer, ['prompt' => $prompt, 'accepted_answers' => [$answer]]);
}

it('creates a deck from the decks page and opens the builder', function (): void {
    ['instructor' => $instructor, 'cohort' => $cohort] = cohortWithStaff();

    $this->actingAs($instructor)->post(route('decks.store', $cohort), ['title' => ' Week 1 '])
        ->assertRedirect(route('decks.show', [$cohort, Deck::query()->sole()]));

    $this->actingAs($instructor)->post(route('decks.store', $cohort), ['title' => 'Week 1'])
        ->assertSessionHasErrors('title');

    $this->actingAs($instructor)->get(route('decks.index', $cohort))
        ->assertOk()->assertSee('Week 1')->assertSee('never published')->assertSee('Open builder');
});

it('adds, orders, saves and publishes items', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $a = bankItem($instructor, $course, 'Question A');
    $b = bankItem($instructor, $course, 'Question B');
    $c = bankItem($instructor, $course, 'Question C');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');

    $builder = Livewire::actingAs($instructor)
        ->test(DeckBuilder::class, ['cohort' => $cohort, 'deck' => $deck])
        ->call('add', $a->id)
        ->call('add', $b->id)
        ->call('add', $c->id)
        ->call('add', $a->id)
        ->call('move', $c->id, -1)
        ->call('remove', $a->id)
        ->assertSet('itemIds', [$c->id, $b->id])
        ->assertSet('dirty', true)
        ->assertSee('Unsaved changes');

    // Nothing is stored before saving.
    expect(DB::table('deck_items')->count())->toBe(0);

    $builder->call('save')->assertSet('dirty', false);
    expect($deck->items()->pluck('items.id')->all())->toBe([$c->id, $b->id]);

    $builder->set('search', 'Question A')
        ->assertSee('Question A')
        ->call('publish')
        ->assertHasNoErrors()
        ->assertSee('Published version 1 with 2 items.');

    $version = DeckVersion::query()->sole();
    expect(array_column($version->items, 'item_id'))->toBe([$c->id, $b->id])
        ->and($c->refresh()->status)->toBe(ItemStatus::Published);

    $builder->call('publish')->assertSee('Nothing to publish: version 1 already has exactly this content.');
    expect(DeckVersion::query()->count())->toBe(1);
});

it('saves pending list changes before publishing', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $item = bankItem($instructor, $course, 'Question A');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');

    Livewire::actingAs($instructor)
        ->test(DeckBuilder::class, ['cohort' => $cohort, 'deck' => $deck])
        ->call('publish')
        ->assertHasErrors('publish')
        ->call('add', $item->id)
        ->call('publish')
        ->assertHasNoErrors()
        ->assertSet('dirty', false);

    expect(DeckVersion::query()->sole()->item_count)->toBe(1);
});

it('marks items that block publishing', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $retired = bankItem($instructor, $course, 'Retired one');
    $fine = bankItem($instructor, $course, 'Fine one');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$retired->id, $fine->id]);
    $retired->forceFill(['status' => ItemStatus::Retired])->save();

    Livewire::actingAs($instructor)
        ->test(DeckBuilder::class, ['cohort' => $cohort, 'deck' => $deck])
        ->call('publish')
        ->assertHasErrors('publish')
        ->assertSet('problems', [$retired->id => 'retired'])
        ->assertSee('Retired — remove it from the deck.')
        ->call('remove', $retired->id)
        ->call('publish')
        ->assertHasNoErrors();

    expect(DeckVersion::query()->sole()->item_count)->toBe(1);
});

it('flags items edited since the last publish', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $item = bankItem($instructor, $course, 'Before');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$item->id]);
    app(PublishDeck::class)->handle($instructor, $deck);
    app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'After', 'accepted_answers' => ['ETag']]);

    Livewire::actingAs($instructor)
        ->test(DeckBuilder::class, ['cohort' => $cohort, 'deck' => $deck])
        ->assertSee('changed since the last publish')
        ->call('publish')
        ->assertSee('Published version 2 with 1 items.');
});

it('never adds or shows items of another course', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort, 'organization' => $organization] = cohortWithStaff();
    $foreign = bankItem($instructor, Course::factory()->for($organization)->create(), 'Foreign question');
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');

    Livewire::actingAs($instructor)
        ->test(DeckBuilder::class, ['cohort' => $cohort, 'deck' => $deck])
        ->assertDontSee('Foreign question')
        ->call('add', $foreign->id)
        ->assertSet('itemIds', [])
        // A tampered list is refused when saved.
        ->set('itemIds', [$foreign->id])
        ->assertDontSee('Foreign question')
        ->call('save')
        ->assertHasErrors('items');

    expect(DB::table('deck_items')->count())->toBe(0);
});

it('lets only admins and the cohort’s instructors open the builder', function (string $who, int $status): void {
    $staff = cohortWithStaff();
    $deck = app(CreateDeck::class)->handle($staff['instructor'], $staff['cohort'], 'Week 1');

    $this->actingAs($staff[$who])->get(route('decks.show', [$staff['cohort'], $deck]))->assertStatus($status);
    $this->actingAs($staff[$who])->post(route('decks.store', $staff['cohort']), ['title' => 'Week 2'])->assertStatus($status === 200 ? 302 : 403);
})->with([
    'org admin' => ['admin', 200],
    'instructor' => ['instructor', 200],
    'teaching assistant' => ['ta', 403],
    'learner' => ['learner', 403],
]);

it('does not open a deck through another cohort’s URL', function (): void {
    ['instructor' => $instructor, 'cohort' => $cohort] = cohortWithStaff();
    $other = Cohort::factory()->for($cohort->course)->create();
    $other->members()->attach($instructor, ['role' => 'instructor']);
    $deck = app(CreateDeck::class)->handle($instructor, $other, 'Elsewhere');

    $this->actingAs($instructor)->get("/cohorts/{$cohort->id}/decks/{$deck->id}")->assertNotFound();
});

it('shows learners the published wording only, without answers or drafts', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'ta' => $ta, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $short = bankItem($instructor, $course, 'Which header carries a validator?', 'SecretAnswerKey');
    $choice = app(CreateItem::class)->handle($instructor, $course, ItemType::MultipleChoice, ['prompt' => 'Pick the directive', 'choices' => ['no-cache', 'no-store'], 'correct_choice' => 1]);
    $cloze = app(CreateItem::class)->handle($instructor, $course, ItemType::Cloze, ['prompt' => 'The {{hiddenclozeanswer}} directive.']);
    bankItem($instructor, $course, 'Draft never in a deck');

    $published = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($published, [$short->id, $choice->id, $cloze->id]);
    app(PublishDeck::class)->handle($instructor, $published);
    app(UpdateItem::class)->handle($instructor, $short, 1, ['prompt' => 'Unpublished new wording', 'accepted_answers' => ['SecretAnswerKey']]);
    app(CreateDeck::class)->handle($instructor, $cohort, 'Unpublished deck');

    foreach ([$learner, $ta] as $member) {
        $this->actingAs($member)->get(route('decks.index', $cohort))
            ->assertOk()
            ->assertSee('Week 1')
            ->assertSee('Which header carries a validator?')
            ->assertSee('no-store')
            ->assertSee('The _____ directive.')
            ->assertDontSee('SecretAnswerKey')
            ->assertDontSee('hiddenclozeanswer')
            ->assertDontSee('correct_index')
            ->assertDontSee('Unpublished new wording')
            ->assertDontSee('Draft never in a deck')
            ->assertDontSee('Unpublished deck')
            ->assertDontSee('Open builder');
    }
});

it('keeps decks of other cohorts away from learners', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $other = Cohort::factory()->for($course)->create();
    $deck = app(CreateDeck::class)->handle($instructor, $other, 'Other cohort deck');
    app(SetDeckItems::class)->handle($deck, [bankItem($instructor, $course, 'Other cohort question')->id]);
    app(PublishDeck::class)->handle($instructor, $deck);

    $this->actingAs($learner)->get(route('decks.index', $cohort))
        ->assertOk()->assertDontSee('Other cohort deck')->assertSee('No deck has been published');
    $this->actingAs($learner)->get(route('decks.index', $other))->assertForbidden();
});
