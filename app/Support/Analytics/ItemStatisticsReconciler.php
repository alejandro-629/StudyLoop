<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Models\ItemStatistic;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Checks stored `item_statistics` against the review logs they were
 * computed from, by a separate path: grouped SQL counts instead of the
 * rollup's chunked fold. For every cohort that has rows it recounts the
 * logs answered before the rows' `computed_through` and reports
 *
 * - `mixed_cut_off`: rows of one cohort computed through different times
 * - `missing_row` / `extra_row`: an answered item version without a row, or the reverse
 * - `count_mismatch`: learners, first_correct, reviews or reviews_correct differ
 * - `rules_version`: computed under other definitions than the current ones
 * - `suppression_mismatch`: suppressed while the group is large enough, or the reverse
 * - `figures_on_suppressed`: a suppressed row carries difficulty or discrimination
 * - `difficulty_mismatch`: the stored p-value is not first_correct ÷ learners, half up
 *
 * Discrimination is not recomputed here (it needs every learner's rest
 * score); the calculator's unit tests and the worked example cover it.
 * Read-only: nothing is written.
 */
final class ItemStatisticsReconciler
{
    public function __construct(private readonly int $minimumGroup) {}

    /**
     * @return list<ReconciliationIssue> ordered by cohort, item, version
     */
    public function issues(?int $cohortId = null): array
    {
        $cohorts = ItemStatistic::query()
            ->when($cohortId !== null, fn ($query) => $query->where('cohort_id', $cohortId))
            ->distinct()
            ->orderBy('cohort_id')
            ->pluck('cohort_id');

        $issues = [];
        foreach ($cohorts as $cohort) {
            array_push($issues, ...$this->cohortIssues((int) $cohort));
        }

        return $issues;
    }

    /**
     * @return list<ReconciliationIssue>
     */
    private function cohortIssues(int $cohortId): array
    {
        $rows = ItemStatistic::query()->where('cohort_id', $cohortId)->orderBy('item_id')->orderBy('item_version')->get();

        $cutOffs = $rows->map(fn (ItemStatistic $row): string => $row->computed_through->utc()->toDateTimeString())->unique()->values();
        if ($cutOffs->count() > 1) {
            return [new ReconciliationIssue($cohortId, null, null, 'mixed_cut_off', null)];
        }
        $through = Carbon::parse((string) $cutOffs->first(), 'UTC');

        $expected = [];
        foreach ($this->recount($cohortId, $through) as $key => $counts) {
            $expected[$key] = $counts;
        }

        $issues = [];
        $stored = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->item_id;
            $key = $itemId.':'.$row->item_version;
            $stored[$key] = true;
            $issue = fn (string $code, ?string $field = null): ReconciliationIssue => new ReconciliationIssue($cohortId, $itemId, $row->item_version, $code, $field);

            if (! isset($expected[$key])) {
                $issues[] = $issue('extra_row');

                continue;
            }

            foreach (['learners', 'first_correct', 'reviews', 'reviews_correct'] as $field) {
                if ($row->{$field} !== $expected[$key][$field]) {
                    $issues[] = $issue('count_mismatch', $field);
                }
            }

            if ($row->rules_version !== ItemStatisticsCalculator::RULES_VERSION) {
                $issues[] = $issue('rules_version');
            }

            $learners = $expected[$key]['learners'];
            if ($row->suppressed !== ($learners < $this->minimumGroup)) {
                $issues[] = $issue('suppression_mismatch');
            }

            if ($row->suppressed) {
                if ($row->difficulty_permille !== null || $row->discrimination_milli !== null) {
                    $issues[] = $issue('figures_on_suppressed');
                }
            } elseif ($learners > 0 && $row->difficulty_permille !== intdiv(2000 * $expected[$key]['first_correct'] + $learners, 2 * $learners)) {
                $issues[] = $issue('difficulty_mismatch');
            }
        }

        foreach ($expected as $key => $counts) {
            if (! isset($stored[$key])) {
                $issues[] = new ReconciliationIssue($cohortId, $counts['item_id'], $counts['item_version'], 'missing_row', null);
            }
        }

        usort($issues, fn (ReconciliationIssue $a, ReconciliationIssue $b): int => [$a->itemId, $a->itemVersion] <=> [$b->itemId, $b->itemVersion]);

        return $issues;
    }

    /**
     * Grouped counts per item version of the logs answered before the cut-off.
     *
     * @return array<string, array{item_id: int, item_version: int, learners: int, first_correct: int, reviews: int, reviews_correct: int}>
     */
    private function recount(int $cohortId, Carbon $through): array
    {
        $totals = DB::table('review_logs')
            ->where('cohort_id', $cohortId)
            ->where('answered_at', '<', $through)
            ->groupBy('item_id', 'item_version')
            ->selectRaw('item_id, item_version, COUNT(*) AS reviews, SUM(CASE WHEN correct THEN 1 ELSE 0 END) AS reviews_correct, COUNT(DISTINCT user_id) AS learners')
            ->get();

        // A learner's first answer to an item version is their log with the lowest id.
        $firsts = DB::table('review_logs')
            ->whereIn('id', fn ($query) => $query->from('review_logs')
                ->where('cohort_id', $cohortId)
                ->where('answered_at', '<', $through)
                ->groupBy('user_id', 'item_id', 'item_version')
                ->selectRaw('MIN(id)'))
            ->groupBy('item_id', 'item_version')
            ->selectRaw('item_id, item_version, SUM(CASE WHEN correct THEN 1 ELSE 0 END) AS first_correct')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->item_version);

        $counts = [];
        foreach ($totals as $row) {
            $key = $row->item_id.':'.$row->item_version;
            $counts[$key] = [
                'item_id' => (int) $row->item_id,
                'item_version' => (int) $row->item_version,
                'learners' => (int) $row->learners,
                'first_correct' => (int) ($firsts[$key]->first_correct ?? 0),
                'reviews' => (int) $row->reviews,
                'reviews_correct' => (int) $row->reviews_correct,
            ];
        }

        return $counts;
    }
}
