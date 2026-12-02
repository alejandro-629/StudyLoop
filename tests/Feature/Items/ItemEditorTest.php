<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Items\CreateItem;
use App\Actions\Items\UpdateItem;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Livewire\Items\ItemEditor;
use App\Models\Course;
use App\Models\Item;
use App\Models\SourceSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

it('creates a multiple-choice item citing a copied passage', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = SourceSection::query()->where('material_version_id', $version->id)->where('heading', 'Cache-Control')->sole();
    $expected = spanOf($version, 'Cache-Control', 'no-store directive forbids storing');

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('type', 'multiple_choice')
        ->set('prompt', 'Which directive forbids storing a response?')
        ->set('choices', ['no-cache', 'no-store'])
        ->call('addChoice')
        ->set('choices.2', 'max-age=0')
        ->set('correct_choice', '1')
        ->set('section_id', (string) $section->id)
        ->set('passage', "  no-store directive\r\nforbids storing  ")
        ->call('save')
        ->assertHasErrors('passage');

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('prompt', 'Which directive forbids storing a response?')
        ->set('choices', ['no-cache', 'no-store', 'max-age=0'])
        ->set('correct_choice', '1')
        ->set('section_id', (string) $section->id)
        ->set('passage', "  no-store directive forbids storing\r\n")
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('items.index', $course));

    $item = Item::query()->sole();
    expect($item->type)->toBe(ItemType::MultipleChoice)
        ->and($item->choices)->toBe(['no-cache', 'no-store', 'max-age=0'])
        ->and($item->answer)->toBe(['correct_index' => 1])
        ->and($item->status)->toBe(ItemStatus::Draft)
        ->and([$item->source_section_id, $item->span_start, $item->span_end])->toBe([$expected['section_id'], $expected['start'], $expected['end']]);
});

it('shows invalid answer keys next to their fields and stores nothing', function (string $type, array $set, array $errors): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    $component = Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('type', $type)
        ->set('prompt', 'A prompt');

    foreach ($set as $property => $value) {
        $component->set($property, $value);
    }

    $component->call('save')->assertHasErrors($errors)->assertNoRedirect();

    expect(Item::query()->count())->toBe(0);
})->with([
    'no correct choice' => ['multiple_choice', ['choices' => ['A', 'B']], ['correct_choice']],
    'repeated choice' => ['multiple_choice', ['choices' => ['Cache', ' cache! '], 'correct_choice' => '0'], ['choices.1']],
    'empty choice' => ['multiple_choice', ['choices' => ['A', ''], 'correct_choice' => '0'], ['choices.1']],
    'correct index out of range' => ['multiple_choice', ['choices' => ['A', 'B'], 'correct_choice' => '5'], ['correct_choice']],
    'cloze without gaps' => ['cloze', [], ['prompt']],
    'cloze with stray braces' => ['cloze', ['prompt' => 'The {{no-store directive'], ['prompt']],
    'no accepted answers' => ['short_answer', ['accepted_answers' => ['', '  ']], ['accepted_answers']],
    'answers equal after normalization' => ['short_answer', ['accepted_answers' => ['ETag', 'etag.']], ['accepted_answers.1']],
    'answer of punctuation only' => ['short_answer', ['accepted_answers' => ['?!']], ['accepted_answers.0']],
    'unknown type' => ['true_false', [], ['type']],
]);

it('saves cloze and short-answer items, ignoring empty answer rows', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('type', 'cloze')
        ->set('prompt', 'The {{ETag|entity tag}} header carries a validator.')
        ->call('save')
        ->assertHasNoErrors();

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('type', 'short_answer')
        ->set('prompt', 'Which header carries a validator?')
        ->set('accepted_answers', ['ETag'])
        ->call('addAnswer')
        ->call('save')
        ->assertHasNoErrors();

    expect(Item::query()->where('type', 'cloze')->sole()->answer)->toBe(['blanks' => [['ETag', 'entity tag']]])
        ->and(Item::query()->where('type', 'short_answer')->sole()->answer)->toBe(['accepted' => ['ETag']]);
});

it('refuses a passage without a section and a section of another course', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $otherCourse = Course::factory()->for($organization)->create();
    $foreign = readyMaterial($instructor, $otherCourse);
    $foreignSection = SourceSection::query()->where('material_version_id', $foreign->id)->firstOrFail();

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course])
        ->set('type', 'cloze')
        ->set('prompt', 'The {{no-store}} directive.')
        ->set('passage', 'no-store')
        ->call('save')
        ->assertHasErrors('source.section_id')
        ->set('section_id', (string) $foreignSection->id)
        ->call('save')
        ->assertHasErrors('source.section_id');

    expect(Item::query()->count())->toBe(0);
});

it('moves a published item back to draft on edit and keeps the deck snapshot', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'Old wording', 'accepted_answers' => ['ETag']]);
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$item->id]);
    $published = app(PublishDeck::class)->handle($instructor, $deck);

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course, 'item' => $item->refresh()])
        ->assertSet('wasPublished', true)
        ->assertSee('Saving a change moves it back to draft')
        ->assertSet('accepted_answers', ['ETag'])
        ->set('prompt', 'New wording')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('items.index', $course));

    expect($item->refresh()->status)->toBe(ItemStatus::Draft)
        ->and($item->version)->toBe(2)
        ->and($published->refresh()->items[0]['prompt'])->toBe('Old wording');
});

it('keeps the stored span when an item is saved with the same passage', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    // "cache" appears twice in the section; the item cites the second one.
    $version = readyMaterial($instructor, $course, "# Notes\nA cache. A cache revalidates.");
    $section = SourceSection::query()->where('material_version_id', $version->id)->sole();
    $text = (string) $version->normalized_text;
    $second = mb_strrpos($text, 'cache', 0, 'UTF-8');
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'What revalidates?',
        'accepted_answers' => ['cache'],
        'source' => ['section_id' => $section->id, 'start' => $second, 'end' => $second + 5],
    ]);

    Livewire::actingAs($instructor)
        ->test(ItemEditor::class, ['course' => $course, 'item' => $item])
        ->assertSet('passage', 'cache')
        ->call('save')
        ->assertHasNoErrors();

    expect($item->refresh()->version)->toBe(1)->and($item->span_start)->toBe($second);
});

it('tells the second editor about a conflicting save and reloads on request', function (): void {
    ['instructor' => $instructor, 'admin' => $admin, 'course' => $course] = cohortWithStaff();
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'First', 'accepted_answers' => ['ETag']]);

    $stale = Livewire::actingAs($instructor)->test(ItemEditor::class, ['course' => $course, 'item' => $item]);
    app(UpdateItem::class)->handle($admin, $item, 1, ['prompt' => 'Saved by the admin', 'accepted_answers' => ['ETag']]);

    $stale->set('prompt', 'Saved by the instructor')
        ->call('save')
        ->assertSet('conflict', true)
        ->assertSee('Someone saved this item after you opened it')
        ->assertNoRedirect()
        ->call('reload')
        ->assertSet('conflict', false)
        ->assertSet('loadedVersion', 2)
        ->assertSet('prompt', 'Saved by the admin');

    expect($item->refresh()->prompt)->toBe('Saved by the admin');
});

it('limits the editor to people who manage the course’s items', function (string $who, int $status): void {
    $staff = cohortWithStaff();
    $item = app(CreateItem::class)->handle($staff['instructor'], $staff['course'], ItemType::ShortAnswer, ['prompt' => 'Q', 'accepted_answers' => ['A']]);

    $this->actingAs($staff[$who])->get(route('items.create', $staff['course']))->assertStatus($status);
    $this->actingAs($staff[$who])->get(route('items.edit', [$staff['course'], $item]))->assertStatus($status);
})->with([
    'org admin' => ['admin', 200],
    'instructor' => ['instructor', 200],
    'teaching assistant' => ['ta', 403],
    'learner' => ['learner', 403],
]);

it('does not open another course’s item through this course’s URL', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $otherCourse = Course::factory()->for($organization)->create();
    $foreign = app(CreateItem::class)->handle($instructor, $otherCourse, ItemType::ShortAnswer, ['prompt' => 'Q', 'accepted_answers' => ['A']]);

    $this->actingAs($instructor)->get("/courses/{$course->id}/items/{$foreign->id}/edit")->assertNotFound();
});

it('lists the item bank for staff with filters and hides edit links from TAs', function (): void {
    ['instructor' => $instructor, 'ta' => $ta, 'learner' => $learner, 'course' => $course] = cohortWithStaff();
    app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'Short one', 'accepted_answers' => ['A']]);
    app(CreateItem::class)->handle($instructor, $course, ItemType::Cloze, ['prompt' => 'A {{gap}} here']);

    $this->actingAs($instructor)->get(route('items.index', $course))
        ->assertOk()->assertSee('Short one')->assertSee('A {{gap}} here')->assertSee('New item');

    $this->actingAs($instructor)->get(route('items.index', [$course, 'type' => 'cloze']))
        ->assertOk()->assertDontSee('Short one')->assertSee('A {{gap}} here');

    $this->actingAs($ta)->get(route('items.index', $course))
        ->assertOk()->assertSee('Short one')->assertDontSee('New item')->assertDontSee('/edit');

    $this->actingAs($learner)->get(route('items.index', $course))->assertForbidden();
});
