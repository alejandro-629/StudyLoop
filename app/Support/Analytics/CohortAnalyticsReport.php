<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use App\Models\Cohort;
use App\Models\ItemStatistic;
use Carbon\CarbonImmutable;

/**
 * What the cohort analytics dashboard shows, built from the stored
 * rollup only. Suppressed rows keep their place in the list but expose
 * no count and no figure; summaries and the chart use shown rows only.
 */
final class CohortAnalyticsReport
{
    /**
     * Difficulty bands for the chart, in thousandths: [from, to).
     *
     * @var list<array{0: int, 1: int}>
     */
    public const BANDS = [[0, 200], [200, 400], [400, 600], [600, 800], [800, 1001]];

    public function __construct(private readonly ItemStatisticsCalculator $calculator) {}

    /**
     * @return array{
     *     computedThrough: CarbonImmutable|null,
     *     minimumGroup: int,
     *     rows: list<ItemStatistic>,
     *     shown: int,
     *     suppressed: int,
     *     needsAttention: int,
     *     medianDifficulty: int|null,
     *     bands: list<array{from: int, to: int, count: int}>,
     * }
     */
    public function for(Cohort $cohort, bool $attentionOnly = false): array
    {
        $all = ItemStatistic::query()
            ->where('cohort_id', $cohort->id)
            ->with('item:id,type,prompt,status')
            ->get()
            ->all();

        $shown = array_values(array_filter($all, fn (ItemStatistic $row): bool => ! $row->suppressed));
        $difficulties = array_map(fn (ItemStatistic $row): int => (int) $row->difficulty_permille, $shown);
        sort($difficulties);

        $bands = array_map(fn (array $band): array => [
            'from' => $band[0],
            'to' => min(1000, $band[1]),
            'count' => count(array_filter($difficulties, fn (int $value): bool => $value >= $band[0] && $value < $band[1])),
        ], self::BANDS);

        $rows = $attentionOnly ? array_values(array_filter($all, self::needsAttention(...))) : $all;
        usort($rows, self::order(...));

        $through = $all === [] ? null : max(array_map(fn (ItemStatistic $row): CarbonImmutable => CarbonImmutable::instance($row->computed_through), $all));

        return [
            'computedThrough' => $through,
            'minimumGroup' => $this->calculator->minimumGroup(),
            'rows' => $rows,
            'shown' => count($shown),
            'suppressed' => count($all) - count($shown),
            'needsAttention' => count(array_filter($all, self::needsAttention(...))),
            'medianDifficulty' => self::median($difficulties),
            'bands' => $bands,
        ];
    }

    /**
     * Shown items whose discrimination is negative (stronger learners miss
     * it more often — often a wrong key) or whose first-try success is
     * below 20 %.
     */
    public static function needsAttention(ItemStatistic $row): bool
    {
        return ! $row->suppressed
            && (($row->discrimination_milli !== null && $row->discrimination_milli < 0) || (int) $row->difficulty_permille < 200);
    }

    /**
     * Middle value of sorted thousandths; the mean of the two middle
     * values (rounded half up) for an even count.
     *
     * @param  list<int>  $sorted
     */
    public static function median(array $sorted): ?int
    {
        $count = count($sorted);
        if ($count === 0) {
            return null;
        }

        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $sorted[$middle] : intdiv($sorted[$middle - 1] + $sorted[$middle] + 1, 2);
    }

    /**
     * Words for a discrimination value in thousandths.
     */
    public static function discriminationLabel(?int $milli): ?string
    {
        return match (true) {
            $milli === null => null,
            $milli < 0 => __('Negative — check the answer key'),
            $milli < 200 => __('Weak'),
            $milli < 300 => __('Fair'),
            default => __('Good'),
        };
    }

    /**
     * Thousandths as a percentage with one decimal, e.g. 645 → "64.5 %".
     */
    public static function percent(int $permille): string
    {
        return sprintf('%d.%d %%', intdiv($permille, 10), $permille % 10);
    }

    /**
     * Thousandths as a signed decimal, e.g. -120 → "−0.120".
     */
    public static function correlation(int $milli): string
    {
        $abs = abs($milli);

        return ($milli < 0 ? '−' : '').sprintf('%d.%03d', intdiv($abs, 1000), $abs % 1000);
    }

    /**
     * Shown before suppressed; needing attention first; then hardest
     * first; then by item id and version.
     */
    private static function order(ItemStatistic $a, ItemStatistic $b): int
    {
        return [$a->suppressed, ! self::needsAttention($a), $a->difficulty_permille ?? 0, $a->item_id, $a->item_version]
            <=> [$b->suppressed, ! self::needsAttention($b), $b->difficulty_permille ?? 0, $b->item_id, $b->item_version];
    }
}
