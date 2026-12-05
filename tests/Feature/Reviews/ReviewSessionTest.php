<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Livewire\Reviews\ReviewSession;
use App\Models\ItemReviewState;
use App\Models\Organization;
use App\Models\ReviewLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-04 15:00:00', 'UTC'));
});

it('walks a learner through cards with feedback and progress', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);

    $session = Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->assertSee('Which directive forbids storing a response?')
        ->assertSee('0 reviewed today')
        ->assertSee('3 cards left');

    // Correct: asks for a recall rating, stores nothing until it is given.
    $session->set('choice', 1)->call('check')
        ->assertSet('phase', 'rating')
        ->assertSee('Correct.');
    expect(ReviewLog::query()->count())->toBe(0);

    $session->call('rate', 'easy')
        ->assertSet('phase', 'feedback')
        ->assertSee('data-due-on="2026-12-05"', escape: false)
        ->assertSee('1 reviewed today')
        ->assertSee('2 cards left');
    expect(ReviewLog::query()->sole()->grade)->toBe(5);

    // Wrong: stored right away, with the expected answer.
    $session->call('next')
        ->assertSee('An _____ lets a cache _____ a response.')
        ->assertDontSee('revalidate')
        ->set('blanks', ['ETag', 'refresh'])
        ->call('check')
        ->assertSet('phase', 'feedback')
        ->assertSee('Not quite. The answer is: ETag · revalidate');

    $session->call('next')->set('text', '304')->call('check')->call('rate', 'hard')
        ->call('next')
        ->assertSee('You are done for today')
        ->assertSee('3 reviewed today');

    expect(ReviewLog::query()->pluck('grade')->all())->toBe([5, 1, 3]);
});

it('stores one review for a double click', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('choice', 1)->call('check')
        ->call('rate', 'good')
        ->call('rate', 'good')
        ->call('check');

    expect(ReviewLog::query()->count())->toBe(1);
});

it('tells the second tab that the card was already answered', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);

    $tabA = Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort]);
    $tabB = Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort]);

    $tabA->set('choice', 0)->call('check')->assertSet('phase', 'feedback');

    $tabB->set('choice', 1)->call('check')->call('rate', 'easy')
        ->assertSee('You already answered this card in another tab')
        ->assertSet('phase', 'answering')
        ->assertSee('An _____ lets a cache _____ a response.');

    expect(ReviewLog::query()->count())->toBe(1)
        ->and(ReviewLog::query()->sole()->grade)->toBe(1);
});

it('resumes where the learner stopped and brings missed cards back the next day', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);

    // Answer the first card wrong, then leave in the middle of the second.
    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('choice', 0)->call('check')
        ->call('next')
        ->set('blanks', ['ETag', 'revalidate']);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->assertSee('An _____ lets a cache _____ a response.')
        ->assertSee('1 reviewed today')
        ->assertSee('2 cards left');

    // Tomorrow the missed card is due again and comes before new ones.
    $this->travel(1)->day();
    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->assertSee('Which directive forbids storing a response?')
        ->assertSee('0 reviewed today')
        ->assertSee('3 cards left');

    expect(ItemReviewState::query()->sole()->due_on?->format('Y-m-d'))->toBe('2026-12-05');
});

it('shows validation problems without storing anything', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->call('check')
        ->assertHasErrors('answer')
        ->assertSet('phase', 'answering')
        ->call('rate', 'easy')
        ->call('next')
        ->assertSee('Which directive forbids storing a response?');

    expect(ReviewLog::query()->count())->toBe(0);
});

it('lets only the cohort’s learners open a review session', function (string $who, int $status): void {
    $staff = cohortWithStaff();
    if ($who === 'outsider') {
        $user = User::factory()->create();
        Organization::factory()->create()->members()->attach($user, ['role' => OrganizationRole::Admin->value]);
    } else {
        $user = $staff[$who];
    }
    reviewDeck($staff['instructor'], $staff['cohort']);

    $this->actingAs($user)->get(route('reviews.session', $staff['cohort']))->assertStatus($status);
})->with([
    'learner' => ['learner', 200],
    'org admin' => ['admin', 403],
    'instructor' => ['instructor', 403],
    'teaching assistant' => ['ta', 403],
    'admin of another organization' => ['outsider', 403],
]);

it('keeps learners of other cohorts and guests out', function (): void {
    ['instructor' => $instructor, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);
    ['learner' => $otherLearner] = cohortWithStaff();

    $this->get(route('reviews.session', $cohort))->assertRedirect(route('login'));
    $this->actingAs($otherLearner)->get(route('reviews.session', $cohort))->assertForbidden();
    Livewire::actingAs($otherLearner)->test(ReviewSession::class, ['cohort' => $cohort])->assertForbidden();
});

it('links learners to the session and keeps answer keys off the page', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'ta' => $ta, 'cohort' => $cohort] = cohortWithStaff();
    reviewDeck($instructor, $cohort);
    $url = route('reviews.session', $cohort);

    $this->actingAs($learner)->get(route('dashboard'))->assertSee($url);
    $this->actingAs($learner)->get(route('decks.index', $cohort))->assertSee($url);
    $this->actingAs($ta)->get(route('dashboard'))->assertDontSee($url);

    $this->actingAs($learner)->get($url)->assertOk()
        ->assertSee('Which directive forbids storing a response?')
        ->assertDontSee('correct_index')
        ->assertDontSee('304 Not Modified');
});

it('shows a calm empty state when nothing is due', function (): void {
    ['learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->assertSee('You are done for today')
        ->assertSee('Nothing is due right now.');

    expect(User::query()->find($learner->id)?->timezone()->getName())->toBe('UTC');
});
