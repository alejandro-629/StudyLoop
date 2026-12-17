<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Models\Cohort;
use App\Models\ItemStatistic;
use App\Models\ReviewLog;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds one cohort's `item_statistics` from its review logs answered
 * before a cut-off. Rerunning with the same cut-off gives the same rows
 * (only `computed_at` moves), so a retried or duplicated job is harmless.
 * Logs are read in id order in chunks; only first attempts and counters
 * are kept in memory.
 */
final class ItemStatisticsRollup
{
    public const CHUNK = 5000;

    public function __construct(
        private readonly ItemStatisticsCalculator $calculator,
        private readonly int $chunk = self::CHUNK,
    ) {}

    /**
     * @return int the number of item versions written
     */
    public function run(Cohort $cohort, DateTimeInterface $through): int
    {
        $through = Carbon::instance($through)->utc();

        /** @var array<string, FirstAttempt> $first */
        $first = [];
        /** @var array<string, array{reviews: int, correct: int}> $counts */
        $counts = [];

        ReviewLog::query()
            ->where('cohort_id', $cohort->id)
            ->where('answered_at', '<', $through)
            ->select(['id', 'user_id', 'item_id', 'item_version', 'correct'])
            ->lazyById($this->chunk)
            ->each(function (ReviewLog $log) use (&$first, &$counts): void {
                $key = $log->item_id.':'.$log->item_version;
                $counts[$key] ??= ['reviews' => 0, 'correct' => 0];
                $counts[$key]['reviews']++;
                $counts[$key]['correct'] += (int) $log->correct;

                // Ids grow with every insert, so the first one seen is the first answer.
                $first[$log->user_id.':'.$key] ??= new FirstAttempt($log->user_id, $log->item_id, $log->item_version, $log->correct);
            });

        $figures = $this->calculator->calculate(array_values($first));
        $now = now()->utc();

        DB::transaction(function () use ($cohort, $figures, $counts, $through, $now): void {
            ItemStatistic::query()->where('cohort_id', $cohort->id)->delete();

            foreach (array_chunk($figures, 500) as $chunk) {
                ItemStatistic::query()->insert(array_map(fn (ItemFigures $figure): array => [
                    'cohort_id' => $cohort->id,
                    'item_id' => $figure->itemId,
                    'item_version' => $figure->itemVersion,
                    'learners' => $figure->learners,
                    'first_correct' => $figure->firstCorrect,
                    'reviews' => $counts[$figure->itemId.':'.$figure->itemVersion]['reviews'],
                    'reviews_correct' => $counts[$figure->itemId.':'.$figure->itemVersion]['correct'],
                    'suppressed' => $figure->suppressed,
                    'difficulty_permille' => $figure->difficultyPermille,
                    'discrimination_milli' => $figure->discriminationMilli,
                    'discrimination_learners' => $figure->discriminationLearners,
                    'discrimination_note' => $figure->discriminationNote,
                    'rules_version' => ItemStatisticsCalculator::RULES_VERSION,
                    'computed_through' => $through,
                    'computed_at' => $now,
                ], $chunk));
            }
        });

        return count($figures);
    }
}
