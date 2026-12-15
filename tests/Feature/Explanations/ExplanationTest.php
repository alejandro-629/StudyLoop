<?php

declare(strict_types=1);

use App\Actions\Explanations\ExplanationNotAvailable;
use App\Actions\Explanations\RequestExplanation;
use App\Actions\Reviews\ItemNotReviewable;
use App\Ai\Agents\ItemExplanationAgent;
use App\Ai\Explanations\MockExplainer;
use App\Enums\AiCallOutcome;
use App\Enums\ExplanationFailureReason;
use App\Enums\ExplanationStatus;
use App\Jobs\ExplainItem;
use App\Livewire\Reviews\ReviewSession;
use App\Models\AiExplanation;
use App\Models\AiUsageRecord;
use App\Models\Cohort;
use App\Models\SourceSection;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-12-15 15:00:00', 'UTC'));
    config(['studyloop.ai.provider' => 'mock', 'studyloop.ai.monthly_token_budget' => 100_000]);
});

/**
 * Requests the explanation for $item as $learner.
 */
function explain(User $learner, Cohort $cohort, array $deck, string $item): AiExplanation
{
    return app(RequestExplanation::class)->handle($learner, $cohort, $deck['version']->id, $deck[$item]->id);
}

it('shows an AI-labelled explanation that quotes the item’s span after a wrong answer', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);

    $session = Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->assertSee('Which directive forbids storing a response?')
        ->assertDontSee('data-why', escape: false)
        ->set('text', 'no-cache')
        ->call('check')
        ->assertSet('phase', 'feedback')
        ->assertSee('data-why', escape: false)
        ->call('why')
        ->assertSee('data-explanation="ready"', escape: false)
        ->assertSee('AI-written explanation · checked against your course material')
        ->assertSee(NO_STORE_SENTENCE)
        ->assertSee('From your course material: HTTP caching › Cache-Control')
        ->assertDontSee('data-why', escape: false);

    $explanation = AiExplanation::query()->sole();
    $text = (string) $deck['material']->normalized_text;

    expect($explanation->status)->toBe(ExplanationStatus::Ready)
        ->and($explanation->item_version)->toBe($deck['short']->version)
        ->and($explanation->model)->toBe(MockExplainer::MODEL)
        ->and($explanation->quote_start)->toBeGreaterThanOrEqual($deck['short']->span_start)
        ->and($explanation->quote_end)->toBeLessThanOrEqual($deck['short']->span_end)
        ->and(mb_substr($text, (int) $explanation->quote_start, $explanation->quote_end - $explanation->quote_start, 'UTF-8'))->toBe($explanation->quote);

    $usage = AiUsageRecord::query()->sole();
    expect($usage->purpose)->toBe(AiUsageRecord::PURPOSE_ITEM_EXPLANATIONS)
        ->and($usage->explanation_id)->toBe($explanation->id)
        ->and($usage->run_id)->toBeNull()
        ->and($usage->outcome)->toBe(AiCallOutcome::Answered)
        ->and($usage->prompt_version)->toBe('item-explanations.v1');

    // The next card starts without a panel.
    $session->call('next')->assertSet('explanationId', null)->assertDontSee('data-explanation=', escape: false);
});

it('only explains cards the learner has answered, in their own cohort', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort, 'course' => $course] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);

    expect(fn () => explain($learner, $cohort, $deck, 'short'))->toThrow(ExplanationNotAvailable::class);

    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);

    expect(fn () => explain($instructor, $cohort, $deck, 'short'))->toThrow(AuthorizationException::class);

    // A deck version of another cohort is not reviewable here.
    $other = Cohort::factory()->for($course)->create();
    $other->members()->attach($learner, ['role' => 'learner']);
    expect(fn () => app(RequestExplanation::class)->handle($learner, $other, $deck['version']->id, $deck['short']->id))
        ->toThrow(ItemNotReviewable::class);

    expect(AiExplanation::query()->count())->toBe(0);
});

it('caches one explanation per item version for every learner', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    $second = User::factory()->create();
    $cohort->members()->attach($second, ['role' => 'learner']);

    answerWrongly($learner, $cohort, $deck['version'], $deck['mc']);
    answerWrongly($second, $cohort, $deck['version'], $deck['mc']);

    $first = explain($learner, $cohort, $deck, 'mc');
    Queue::fake();
    $again = explain($second, $cohort, $deck, 'mc');

    expect($again->id)->toBe($first->id)
        ->and($again->status)->toBe(ExplanationStatus::Ready)
        ->and($again->quote)->toBe('An ETag lets a cache revalidate.')
        ->and(AiUsageRecord::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('falls back to "not covered" without a model call when the item cites no source', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['unsourced']);
    Queue::fake();

    $explanation = explain($learner, $cohort, $deck, 'unsourced');

    expect($explanation->status)->toBe(ExplanationStatus::NotCovered)
        ->and($explanation->failure_reason)->toBe(ExplanationFailureReason::NoSource)
        ->and($explanation->source_section_id)->toBeNull();
    Queue::assertNothingPushed();
    expect(AiUsageRecord::query()->count())->toBe(0);
});

it('says "not covered" when the span does not state the answer', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['offTopic']);

    $explanation = explain($learner, $cohort, $deck, 'offTopic');

    expect($explanation->status)->toBe(ExplanationStatus::NotCovered)
        ->and($explanation->failure_reason)->toBeNull()
        ->and($explanation->explanation)->toBeNull()
        ->and($explanation->quote)->toBeNull();
});

it('locates the model’s quote itself and keeps it inside the span', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);
    config(['studyloop.ai.provider' => 'hosted']);

    $sent = null;
    ItemExplanationAgent::fake(function (string $prompt) use (&$sent): array {
        $sent = $prompt;

        return ['covered' => true, 'explanation' => 'Storing the response is forbidden by no-store.', 'quote' => 'forbids storing the response'];
    });

    $explanation = explain($learner, $cohort, $deck, 'short');
    $offset = mb_strpos(NO_STORE_SENTENCE, 'forbids storing the response', 0, 'UTF-8');

    expect($explanation->status)->toBe(ExplanationStatus::Ready)
        ->and($explanation->quote_start)->toBe($deck['short']->span_start + $offset)
        ->and($explanation->quote_end)->toBe($deck['short']->span_start + $offset + mb_strlen('forbids storing the response'))
        // Only the span and the question are sent, never the learner's answer.
        ->and($sent)->toContain(NO_STORE_SENTENCE)
        ->and($sent)->toContain('Correct answer: no-store')
        ->and($sent)->not->toContain('no idea')
        ->and($sent)->not->toContain('Caches keep copies of responses.');
});

it('refuses answers that break the explanation rules and shows nothing from them', function (array $answer, array $codes): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);
    config(['studyloop.ai.provider' => 'hosted']);
    ItemExplanationAgent::fake([$answer]);

    $explanation = explain($learner, $cohort, $deck, 'short');

    expect($explanation->status)->toBe(ExplanationStatus::Failed)
        ->and($explanation->failure_reason)->toBe(ExplanationFailureReason::InvalidOutput)
        ->and($explanation->problems)->toBe($codes)
        ->and($explanation->explanation)->toBeNull()
        ->and($explanation->quote)->toBeNull()
        ->and($explanation->canRetry())->toBeFalse()
        ->and(AiUsageRecord::query()->sole()->outcome)->toBe(AiCallOutcome::InvalidOutput);
})->with([
    'quote from outside the span' => [['covered' => true, 'explanation' => 'Caches keep copies.', 'quote' => 'Caches keep copies of responses.'], ['quote_not_in_span']],
    'paraphrased quote' => [['covered' => true, 'explanation' => 'It forbids it.', 'quote' => 'The no-store directive prevents storing the response.'], ['quote_not_in_span']],
    'too short a quote' => [['covered' => true, 'explanation' => 'It forbids it.', 'quote' => 'no-store'], ['quote_too_short']],
    'empty explanation' => [['covered' => true, 'explanation' => '  ', 'quote' => NO_STORE_SENTENCE], ['explanation_length']],
    'too long' => [['covered' => true, 'explanation' => str_repeat('a', 601), 'quote' => NO_STORE_SENTENCE], ['explanation_length']],
    'a link' => [['covered' => true, 'explanation' => 'See https://example.test for details.', 'quote' => NO_STORE_SENTENCE], ['explanation_content']],
    'markup' => [['covered' => true, 'explanation' => 'Read <script>alert(1)</script>.', 'quote' => NO_STORE_SENTENCE], ['explanation_content']],
    'hidden characters' => [['covered' => true, 'explanation' => "No\u{200B}store.", 'quote' => NO_STORE_SENTENCE], ['explanation_content']],
    'several rules at once' => [['covered' => true, 'explanation' => '', 'quote' => 'Caches keep copies of responses.'], ['explanation_length', 'quote_not_in_span']],
    'not covered as a string' => [['covered' => 'false', 'explanation' => '', 'quote' => ''], ['malformed']],
    'no quote field' => [['covered' => true, 'explanation' => 'It forbids it.'], ['malformed']],
]);

it('never sends a span that no longer matches its hash', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);
    SourceSection::query()->whereKey($deck['short']->source_section_id)->update(['text_hash' => str_repeat('0', 64)]);
    config(['studyloop.ai.provider' => 'hosted']);
    ItemExplanationAgent::fake()->preventStrayPrompts();

    $explanation = explain($learner, $cohort, $deck, 'short');

    expect($explanation->status)->toBe(ExplanationStatus::Failed)
        ->and($explanation->failure_reason)->toBe(ExplanationFailureReason::SourceChanged)
        ->and($explanation->canRetry())->toBeFalse()
        ->and(AiUsageRecord::query()->count())->toBe(0);
});

it('fails as model_unavailable after an outage and queues again once the retry delay has passed', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);
    config(['studyloop.ai.provider' => 'hosted']);
    ItemExplanationAgent::fake(fn () => throw new RuntimeException('provider down'));

    Queue::fake();
    $explanation = explain($learner, $cohort, $deck, 'short');
    Queue::assertPushed(ExplainItem::class, 1);

    $job = new ExplainItem($explanation->id);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    $job->failed(new RuntimeException('provider down'));

    $explanation->refresh();
    expect($explanation->status)->toBe(ExplanationStatus::Failed)
        ->and($explanation->failure_reason)->toBe(ExplanationFailureReason::ModelUnavailable)
        ->and(AiUsageRecord::query()->sole()->outcome)->toBe(AiCallOutcome::Error)
        ->and(AiUsageRecord::query()->sole()->error_class)->toBe(RuntimeException::class);

    // Too soon: the failure is returned as it is.
    expect(explain($learner, $cohort, $deck, 'short')->status)->toBe(ExplanationStatus::Failed);
    Queue::assertPushed(ExplainItem::class, 1);

    $this->travel(11)->minutes();
    $retried = explain($learner, $cohort, $deck, 'short');

    expect($retried->id)->toBe($explanation->id)
        ->and($retried->status)->toBe(ExplanationStatus::Pending)
        ->and($retried->failure_reason)->toBeNull();
    Queue::assertPushed(ExplainItem::class, 2);
});

it('stops at an exhausted token budget', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    explainableDeck($instructor, $cohort);
    config(['studyloop.ai.monthly_token_budget' => 0]);

    Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('text', 'no-cache')
        ->call('check')
        ->call('why')
        ->assertSee('data-explanation="failed"', escape: false)
        ->assertSee('An explanation is not available right now. Try again later, or ask your instructor.')
        ->assertDontSee('Try again</button>', escape: false);

    $explanation = AiExplanation::query()->sole();
    expect($explanation->status)->toBe(ExplanationStatus::Failed)
        ->and($explanation->failure_reason)->toBe(ExplanationFailureReason::BudgetExhausted)
        ->and(AiUsageRecord::query()->count())->toBe(0);
});

it('writes a pending explanation once even when its job runs twice', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['short']);
    Queue::fake();
    $explanation = explain($learner, $cohort, $deck, 'short');

    app()->call([new ExplainItem($explanation->id), 'handle']);
    app()->call([new ExplainItem($explanation->id), 'handle']);

    expect($explanation->refresh()->status)->toBe(ExplanationStatus::Ready)
        ->and($explanation->attempts)->toBe(1)
        ->and(AiUsageRecord::query()->count())->toBe(1);
});

it('shows a pending panel that polls, and ignores a tampered explanation id', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'cohort' => $cohort] = cohortWithStaff();
    $deck = explainableDeck($instructor, $cohort);
    answerWrongly($learner, $cohort, $deck['version'], $deck['mc']);
    Queue::fake();
    $other = explain($learner, $cohort, $deck, 'mc');

    $session = Livewire::actingAs($learner)->test(ReviewSession::class, ['cohort' => $cohort])
        ->set('text', 'nope')
        ->call('check')
        ->call('why')
        ->assertSee('data-explanation="pending"', escape: false)
        ->assertSee('wire:poll.2s', escape: false)
        ->assertSee('Preparing an explanation from your course material…');

    // The card on screen is the short-answer item; another item's
    // explanation is not shown even if the id is swapped in.
    $session->set('explanationId', $other->id)
        ->assertDontSee('data-explanation=', escape: false)
        ->assertSee('data-why', escape: false);
});
