<?php

declare(strict_types=1);

namespace App\Actions\Reviews;

use App\Enums\RecallRating;
use App\Models\Cohort;
use App\Models\ItemReviewState;
use App\Models\ReviewLog;
use App\Models\User;
use App\Support\Reviews\AnswerGrader;
use App\Support\Reviews\CardSnapshot;
use App\Support\Reviews\InvalidReviewResponse;
use App\Support\Reviews\SchedulerRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\StudyDay;

/**
 * Records one answer and moves the card's schedule forward.
 *
 * - The answer is graded against the item snapshot in the deck version
 *   the learner was shown, never the live item bank.
 * - Idempotency: the same key with the same deck version, item, response
 *   and rating returns the first result (`replayed`) and stores nothing;
 *   the same key with anything else is refused ({@see IdempotencyKeyReused}).
 * - State version: the caller sends the card version it showed. If the
 *   card has moved on (another tab answered it), the answer is refused
 *   ({@see StaleReviewState}). The unique (learner, cohort, item,
 *   state_version) index backs this up in the database.
 * - The study day comes from the server clock and the learner's timezone
 *   (04:00 boundary). If a timezone change would date the answer before
 *   the previous one, the previous study day is used instead.
 * - Algorithm: a card's first answer uses the algorithm the feature flag
 *   selects ({@see SchedulerRegistry}); later answers keep the algorithm
 *   stored with the card.
 *
 * Callers authorize first (`CohortPolicy::review`).
 */
final class SubmitReview
{
    public const KEY_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/';

    public function __construct(
        private readonly SchedulerRegistry $schedulers,
        private readonly AnswerGrader $grader,
    ) {}

    /**
     * @param  array<string, mixed>  $response
     *
     * @throws InvalidReviewResponse
     * @throws ItemNotReviewable
     * @throws IdempotencyKeyReused
     * @throws StaleReviewState
     */
    public function handle(
        User $learner,
        Cohort $cohort,
        int $deckVersionId,
        int $itemId,
        int $expectedStateVersion,
        array $response,
        ?RecallRating $rating,
        string $idempotencyKey,
        ?int $elapsedMs = null,
    ): ReviewOutcome {
        if (preg_match(self::KEY_PATTERN, $idempotencyKey) !== 1) {
            throw new InvalidReviewResponse('The idempotency key must be 16–64 letters, digits, "-" or "_".');
        }

        $snapshot = CardSnapshot::find($cohort, $deckVersionId, $itemId);
        $graded = $this->grader->grade($snapshot, $response, $rating);

        // The rating only matters for correct answers; leave it out of the
        // fingerprint otherwise so a retry with another rating still matches.
        $fingerprint = hash('sha256', (string) json_encode([
            'deck_version_id' => $deckVersionId,
            'item_id' => $itemId,
            'response' => $graded->response,
            'grade' => $graded->grade->value,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $attempt = fn (): ReviewOutcome => DB::transaction(function () use ($learner, $cohort, $deckVersionId, $itemId, $snapshot, $graded, $fingerprint, $expectedStateVersion, $idempotencyKey, $elapsedMs): ReviewOutcome {
            $state = $this->lockState($learner, $cohort, $itemId);

            $previous = $this->findByKey($learner, $idempotencyKey);
            if ($previous !== null) {
                return $this->replay($previous, $fingerprint, $graded->expected);
            }

            if ($state->version !== $expectedStateVersion) {
                throw new StaleReviewState($state->version);
            }

            $scheduler = $state->version === 0
                ? $this->schedulers->default()
                : $this->schedulers->for($state->algorithm);
            $current = $state->toSchedulerState();
            $answeredAt = now()->utc();
            $timezone = $learner->timezone();
            $day = StudyDay::at($answeredAt, $timezone);
            if ($current->lastReviewedOn !== null && $day->isBefore($current->lastReviewedOn)) {
                $day = $current->lastReviewedOn;
            }

            $next = $scheduler->review($current, new Review($graded->grade, $day));

            $log = ReviewLog::query()->create([
                'user_id' => $learner->id,
                'cohort_id' => $cohort->id,
                'item_id' => $itemId,
                'deck_version_id' => $deckVersionId,
                'item_version' => $snapshot['item_version'],
                'idempotency_key' => $idempotencyKey,
                'state_version' => $state->version,
                'response' => $graded->response,
                'request_sha256' => $fingerprint,
                'correct' => $graded->correct,
                'grade' => $graded->grade->value,
                'grading_rules' => AnswerGrader::RULES_VERSION,
                'algorithm' => $scheduler->algorithm(),
                'answered_at' => $answeredAt,
                'timezone' => $timezone->getName(),
                'study_day' => $day->toString(),
                'due_on' => (string) $next->dueOn?->toString(),
                'elapsed_ms' => $elapsedMs === null ? null : max(0, min($elapsedMs, 86_400_000)),
            ]);

            $state->fill([
                ...ItemReviewState::columnsFor($next),
                'algorithm' => $scheduler->algorithm(),
                'version' => $state->version + 1,
            ])->save();

            return new ReviewOutcome($log, $graded->expected, false);
        });

        try {
            return $attempt();
        } catch (UniqueConstraintViolationException) {
            // A concurrent request with the same key (for another card) or
            // the same state version won the race. Decide again on what it stored.
            $previous = $this->findByKey($learner, $idempotencyKey);
            if ($previous !== null) {
                return $this->replay($previous, $fingerprint, $graded->expected);
            }

            throw new StaleReviewState((int) ItemReviewState::query()
                ->where(['user_id' => $learner->id, 'cohort_id' => $cohort->id, 'item_id' => $itemId])
                ->value('version'));
        }
    }

    private function lockState(User $learner, Cohort $cohort, int $itemId): ItemReviewState
    {
        $key = ['user_id' => $learner->id, 'cohort_id' => $cohort->id, 'item_id' => $itemId];

        $scheduler = $this->schedulers->default();

        ItemReviewState::query()->insertOrIgnore([
            ...$key,
            'algorithm' => $scheduler->algorithm(),
            ...ItemReviewState::columnsFor($scheduler->replay([])),
            'version' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ItemReviewState::query()->where($key)->lockForUpdate()->firstOrFail();
    }

    private function findByKey(User $learner, string $idempotencyKey): ?ReviewLog
    {
        return ReviewLog::query()
            ->where('user_id', $learner->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * @param  list<string>  $expected
     */
    private function replay(ReviewLog $previous, string $fingerprint, array $expected): ReviewOutcome
    {
        if (! hash_equals($previous->request_sha256, $fingerprint)) {
            throw new IdempotencyKeyReused('This idempotency key was already used for a different answer.');
        }

        return new ReviewOutcome($previous, $expected, true);
    }
}
