<?php

declare(strict_types=1);

use App\Actions\Disputes\DisputeAlreadyDecided;
use App\Actions\Disputes\DisputeNotAllowed;
use App\Actions\Disputes\OpenDispute;
use App\Actions\Disputes\ResolveDispute;
use App\Actions\Reviews\ItemNotReviewable;
use App\Enums\CohortRole;
use App\Enums\DisputeReason;
use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\ItemStatus;
use App\Enums\OrganizationRole;
use App\Livewire\Disputes\DisputeQueue;
use App\Livewire\Reviews\ReviewSession;
use App\Models\Cohort;
use App\Models\Dispute;
use App\Models\Organization;
use App\Models\User;
use App\Support\Reviews\DueQueue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use StudyLoop\Scheduler\StudyDay;

require_once __DIR__.'/../Explanations/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-15 15:00:00', 'UTC'));
});

/**
 * A cohort with a published deck whose short-answer card the learner
 * answered wrongly.
 *
 * @return array<string, mixed>
 */
function disputedSetup(): array
{
    $staff = cohortWithStaff();
    $deck = explainableDeck($staff['instructor'], $staff['cohort']);
    answerWrongly($staff['learner'], $staff['cohort'], $deck['version'], $deck['short']);

    return [...$staff, 'deck' => $deck];
}

function openDispute(array $setup, DisputeReason $reason = DisputeReason::AnswerKeyWrong, ?string $note = 'no-cache should count'): Dispute
{
    return app(OpenDispute::class)->handle($setup['learner'], $setup['cohort'], $setup['deck']['version']->id, $setup['deck']['short']->id, $reason, $note);
}

it('lets a learner dispute an answered card from the review session', function (): void {
    ['learner' => $learner, 'cohort' => $cohort, 'deck' => $deck] = $setup = disputedSetup();
    answerWrongly($learner, $cohort, $deck['version'], $deck['mc']);

    // The first due card is the short answer again only tomorrow; answer the next new card.
    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('text', 'Cache-Control')
        ->call('check')
        ->call('rate', 'good')
        ->assertSee('data-start-dispute', escape: false)
        ->call('startDispute')
        ->call('dispute')
        ->assertHasErrors('disputeReason')
        ->set('disputeReason', 'other')
        ->call('dispute')
        ->assertHasErrors('disputeNote')
        ->set('disputeReason', 'question_unclear')
        ->set('disputeNote', "Two headers\u{200B} could fit.\u{0007}")
        ->call('dispute')
        ->assertHasNoErrors()
        ->assertSee('data-dispute="open"', escape: false)
        ->assertSee('Waiting for a decision')
        ->assertDontSee('data-start-dispute', escape: false);

    $dispute = Dispute::query()->sole();
    expect($dispute->item_id)->toBe($deck['offTopic']->id)
        ->and($dispute->user_id)->toBe($learner->id)
        ->and($dispute->reason)->toBe(DisputeReason::QuestionUnclear)
        ->and($dispute->note)->toBe('Two headers could fit.')
        ->and($dispute->status)->toBe(DisputeStatus::Open)
        ->and($dispute->review_log_id)->not->toBeNull();
});

it('refuses disputes before answering, twice, outside the cohort decks or by staff', function (): void {
    $setup = disputedSetup();
    ['learner' => $learner, 'cohort' => $cohort, 'deck' => $deck] = $setup;
    $open = app(OpenDispute::class);

    expect(fn () => $open->handle($learner, $cohort, $deck['version']->id, $deck['mc']->id, DisputeReason::AnswerKeyWrong, null))
        ->toThrow(DisputeNotAllowed::class, 'Answer this card before disputing it.');

    openDispute($setup);
    expect(fn () => openDispute($setup))->toThrow(DisputeNotAllowed::class, 'You already disputed this card.');

    $other = Cohort::factory()->for($setup['course'])->create();
    $other->members()->attach($learner, ['role' => CohortRole::Learner->value]);
    expect(fn () => $open->handle($learner, $other, $deck['version']->id, $deck['short']->id, DisputeReason::AnswerKeyWrong, null))
        ->toThrow(ItemNotReviewable::class);

    foreach (['ta', 'instructor', 'admin'] as $who) {
        expect(fn () => $open->handle($setup[$who], $cohort, $deck['version']->id, $deck['short']->id, DisputeReason::AnswerKeyWrong, null))
            ->toThrow(AuthorizationException::class);
    }

    expect(fn () => $open->handle($learner, $cohort, $deck['version']->id, $deck['short']->id, DisputeReason::Other, str_repeat('a', 1001)))
        ->toThrow(ValidationException::class);
    expect(Dispute::query()->count())->toBe(1);
});

it('shows the TA queue with the card as shown, the answer key and the learner’s answer', function (): void {
    $setup = disputedSetup();
    openDispute($setup, note: '<script>alert(1)</script> no-cache');

    Livewire::actingAs($setup['ta'])->test(DisputeQueue::class, ['cohort' => $setup['cohort']])
        ->assertSee('1 open dispute')
        ->assertSee('Which directive forbids storing a response?')
        ->assertSee('Answer key: no-store')
        ->assertSee('Learner answered: no idea')
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; no-cache', escape: false)
        ->assertDontSee('<script>alert(1)</script>', escape: false)
        ->assertSee($setup['learner']->name);
});

it('retires the card when a TA upholds the dispute, so it leaves every learner’s queue', function (): void {
    $setup = disputedSetup();
    $dispute = openDispute($setup);
    $learner2 = User::factory()->create();
    $setup['organization']->members()->attach($learner2, ['role' => OrganizationRole::Member->value]);
    $setup['cohort']->members()->attach($learner2, ['role' => CohortRole::Learner->value]);
    $today = StudyDay::at(now(), $learner2->timezone());

    $before = array_map(fn ($card): int => $card->item['item_id'], DueQueue::for($learner2, $setup['cohort'], $today));
    expect($before)->toContain($setup['deck']['short']->id);

    Livewire::actingAs($setup['ta'])->test(DisputeQueue::class, ['cohort' => $setup['cohort']])
        ->call('decide', $dispute->id)
        ->call('resolve')
        ->assertHasErrors('resolution')
        ->set('resolution', 'retire_item')
        ->call('resolve')
        ->assertHasErrors('resolutionNote')
        ->set('resolutionNote', 'You are right: the card was ambiguous.')
        ->call('resolve')
        ->assertHasNoErrors()
        ->assertSee('Decision saved: Upheld: retire the card')
        ->assertSee('0 open disputes');

    $dispute->refresh();
    expect($dispute->status)->toBe(DisputeStatus::Resolved)
        ->and($dispute->resolution)->toBe(DisputeResolution::RetireItem)
        ->and($dispute->resolver_id)->toBe($setup['ta']->id)
        ->and($dispute->resolved_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($setup['deck']['short']->refresh()->status)->toBe(ItemStatus::Retired);

    $after = array_map(fn ($card): int => $card->item['item_id'], DueQueue::for($learner2, $setup['cohort'], $today));
    expect($after)->not->toContain($setup['deck']['short']->id)
        ->and($after)->toContain($setup['deck']['mc']->id);

    Livewire::actingAs($setup['ta'])->withQueryParams(['show' => 'decided'])->test(DisputeQueue::class, ['cohort' => $setup['cohort']])
        ->assertSee('You are right: the card was ambiguous.')
        ->assertSee($setup['ta']->name);
});

it('records a rejection without touching the item and decides each dispute once', function (): void {
    $setup = disputedSetup();
    $dispute = openDispute($setup);
    $resolve = app(ResolveDispute::class);

    $resolve->handle($setup['instructor'], $dispute, DisputeResolution::AnswerStands, 'No-cache still stores the response.');

    expect(fn () => $resolve->handle($setup['admin'], $dispute, DisputeResolution::RetireItem, 'Retire it.'))
        ->toThrow(DisputeAlreadyDecided::class);

    $dispute->refresh();
    expect($dispute->status)->toBe(DisputeStatus::Rejected)
        ->and($dispute->resolution)->toBe(DisputeResolution::AnswerStands)
        ->and($dispute->resolver_id)->toBe($setup['instructor']->id)
        ->and($setup['deck']['short']->refresh()->status)->not->toBe(ItemStatus::Retired);

    // A stale queue tab is told so instead of overwriting the decision.
    Livewire::actingAs($setup['ta'])->test(DisputeQueue::class, ['cohort' => $setup['cohort']])
        ->set('deciding', $dispute->id)
        ->set('resolution', 'retire_item')
        ->set('resolutionNote', 'Too late.')
        ->call('resolve')
        ->assertSee('This dispute was already decided.');

    expect($dispute->refresh()->resolution)->toBe(DisputeResolution::AnswerStands);
});

it('shows the learner the decision on the card', function (): void {
    $setup = disputedSetup();
    $dispute = openDispute($setup);
    app(ResolveDispute::class)->handle($setup['ta'], $dispute, DisputeResolution::NeedsCorrection, 'Thanks, we will fix the wording.');

    $this->travel(1)->days();

    Livewire::actingAs($setup['learner'])->test(ReviewSession::class, ['cohort' => $setup['cohort']])
        ->assertSee('Which directive forbids storing a response?')
        ->set('text', 'no-store')
        ->call('check')
        ->call('rate', 'good')
        ->assertSee('data-dispute="resolved"', escape: false)
        ->assertSee('Upheld: the card needs a correction')
        ->assertSee('Thanks, we will fix the wording.');
});

it('keeps the queue to the cohort’s staff and its own disputes', function (string $who, int $status): void {
    $setup = disputedSetup();

    if ($who === 'outsider') {
        $user = User::factory()->create();
        Organization::factory()->create()->members()->attach($user, ['role' => OrganizationRole::Admin->value]);
    } else {
        $user = $setup[$who];
    }

    $this->actingAs($user)->get(route('disputes.index', $setup['cohort']))->assertStatus($status);
})->with([
    'org admin' => ['admin', 200],
    'instructor' => ['instructor', 200],
    'teaching assistant' => ['ta', 200],
    'learner' => ['learner', 403],
    'admin of another organization' => ['outsider', 403],
]);

it('ignores dispute ids from another cohort', function (): void {
    $setup = disputedSetup();
    $other = disputedSetup();
    $foreign = openDispute($other);

    Livewire::actingAs($setup['ta'])->test(DisputeQueue::class, ['cohort' => $setup['cohort']])
        ->call('decide', $foreign->id)
        ->assertSet('deciding', null)
        ->set('deciding', $foreign->id)
        ->set('resolution', 'retire_item')
        ->set('resolutionNote', 'Not mine.')
        ->call('resolve')
        ->assertDontSee('Decision saved');

    expect($foreign->refresh()->status)->toBe(DisputeStatus::Open)
        ->and(fn () => app(ResolveDispute::class)->handle($setup['ta'], $foreign, DisputeResolution::RetireItem, 'Not mine.'))
        ->toThrow(AuthorizationException::class);
});
