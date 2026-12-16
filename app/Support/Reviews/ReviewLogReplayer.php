<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Models\ItemReviewState;
use App\Models\ReviewLog;
use StudyLoop\Scheduler\ReviewState;

/**
 * Rebuilds scheduling state from the append-only review logs. Stored
 * state must always equal this fold; {@see self::mismatches()} lists the
 * cards where it does not. Each card is replayed with the algorithm stored
 * with it, and every log of the card must name that algorithm.
 */
final class ReviewLogReplayer
{
    public function __construct(private readonly SchedulerRegistry $schedulers) {}

    /**
     * Replays a card's logs. Without an algorithm the one named by the
     * card's first log is used (the feature flag's default when it has none).
     */
    public function rebuild(int $userId, int $cohortId, int $itemId, ?string $algorithm = null): ReviewState
    {
        $logs = ReviewLog::query()
            ->where(['user_id' => $userId, 'cohort_id' => $cohortId, 'item_id' => $itemId])
            ->orderBy('state_version')
            ->get();

        $algorithm ??= $logs->first()?->algorithm;
        $scheduler = $algorithm === null ? $this->schedulers->default() : $this->schedulers->for($algorithm);

        return $scheduler->replay($logs->map(fn (ReviewLog $log) => $log->toSchedulerReview()));
    }

    /**
     * Cards whose stored state differs from the replayed logs, or whose
     * version differs from the number of logs.
     *
     * @return list<array{user_id: int, cohort_id: int, item_id: int, stored: array<string, mixed>, replayed: array<string, mixed>}>
     */
    public function mismatches(?int $userId = null): array
    {
        $mismatches = [];

        $states = ItemReviewState::query()
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->orderBy('id')
            ->get();

        foreach ($states as $state) {
            $replayed = $this->rebuild($state->user_id, $state->cohort_id, $state->item_id, $state->algorithm);
            $stored = $state->toSchedulerState();
            $otherAlgorithm = ReviewLog::query()
                ->where(['user_id' => $state->user_id, 'cohort_id' => $state->cohort_id, 'item_id' => $state->item_id])
                ->where('algorithm', '!=', $state->algorithm)
                ->exists();

            if ($otherAlgorithm || ! $stored->equals($replayed) || $state->version !== $replayed->reviewCount) {
                $mismatches[] = [
                    'user_id' => $state->user_id,
                    'cohort_id' => $state->cohort_id,
                    'item_id' => $state->item_id,
                    'stored' => [...$stored->toArray(), 'version' => $state->version, 'algorithm' => $state->algorithm],
                    'replayed' => $replayed->toArray(),
                ];
            }
        }

        return $mismatches;
    }
}
