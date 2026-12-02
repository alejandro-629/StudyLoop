<?php

declare(strict_types=1);

use App\Models\DeckVersion;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['session.driver' => 'file']);
});

it('lets an instructor write an item, build a deck and publish it for learners', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();

    $this->actingAs($instructor);

    // Write a short-answer item in the editor.
    visit(route('items.create', $course, absolute: false))
        ->assertSee('New item')
        ->click('Short answer')
        ->fill('prompt', 'Which response header carries a validator?')
        ->fill('answer-0', 'ETag')
        ->press('Save item')
        ->assertPathIs("/courses/{$course->id}/items")
        ->assertSee('Item saved as a draft.')
        ->assertSee('Which response header carries a validator?')
        ->assertNoJavaScriptErrors();

    // Create a deck, add the item and publish.
    visit(route('decks.index', $cohort, absolute: false))
        ->fill('title', 'Week 1')
        ->press('Create deck')
        ->assertSee('Deck “Week 1” created.')
        ->assertSee('Not published yet.')
        ->press('Add')
        ->assertSee('Unsaved changes')
        ->press('Publish new version')
        ->assertSee('Published version 1 with 1 items.')
        ->assertNoJavaScriptErrors();

    expect(DeckVersion::query()->sole()->item_count)->toBe(1)
        ->and(Item::query()->sole()->status->value)->toBe('published');

    // The learner sees the prompt, never the answer key.
    $this->actingAs($learner);

    visit(route('decks.index', $cohort, absolute: false))
        ->assertSee('Week 1')
        ->assertSee('Which response header carries a validator?')
        ->assertDontSee('ETag')
        ->assertDontSee('Open builder');
});
