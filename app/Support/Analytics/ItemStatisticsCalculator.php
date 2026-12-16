<?php

declare(strict_types=1);

namespace App\Support\Analytics;

use InvalidArgumentException;

/**
 * Classical item statistics from first attempts (docs/analytics/item-statistics.md).
 *
 * - Only each learner's first answer to an item version counts: later
 *   answers are spaced repetitions of a card they have already seen.
 * - Difficulty is the share of learners correct on the first try (the
 *   p-value), in thousandths, rounded half up. Higher means easier.
 * - Discrimination is the corrected point-biserial correlation between
 *   being correct on this item and the learner's rest score: their share
 *   correct on the first try over every other item of the cohort (all
 *   versions of this item left out). Learners who answered no other item
 *   are left out of it. Rounded to thousandths, half away from zero.
 * - Groups of fewer than the minimum learners are suppressed: no
 *   difficulty and no discrimination are derived from them at all.
 *
 * Pure: no database, no clock. The same attempts always give the same figures.
 */
final class ItemStatisticsCalculator
{
    /**
     * Bump when a definition changes; stored with every row.
     */
    public const RULES_VERSION = 1;

    public const NOTE_SUPPRESSED = 'suppressed';

    public const NOTE_TOO_FEW_WITH_OTHER_ITEMS = 'too_few_with_other_items';

    public const NOTE_NO_VARIATION = 'no_variation';

    public const NOTE_EQUAL_OTHER_SCORES = 'equal_other_scores';

    public function __construct(private readonly int $minimumGroup)
    {
        if ($minimumGroup < 2) {
            throw new InvalidArgumentException('The minimum group size must be at least 2.');
        }
    }

    public function minimumGroup(): int
    {
        return $this->minimumGroup;
    }

    /**
     * @param  iterable<FirstAttempt>  $attempts  at most one per learner and item version
     * @return list<ItemFigures> ordered by item id, then item version
     */
    public function calculate(iterable $attempts): array
    {
        /** @var array<string, array<int, bool>> $byKey learners' correctness per item version */
        $byKey = [];
        /** @var array<string, array{0: int, 1: int}> $keys */
        $keys = [];
        /** @var array<int, array{answered: int, correct: int}> $totals */
        $totals = [];
        /** @var array<int, array<int, array{answered: int, correct: int}>> $perItem */
        $perItem = [];

        foreach ($attempts as $attempt) {
            $key = $attempt->itemId.':'.$attempt->itemVersion;
            if (isset($byKey[$key][$attempt->userId])) {
                throw new InvalidArgumentException(sprintf('Learner %d has two first attempts at item %s.', $attempt->userId, $key));
            }

            $byKey[$key][$attempt->userId] = $attempt->correct;
            $keys[$key] = [$attempt->itemId, $attempt->itemVersion];

            $totals[$attempt->userId] ??= ['answered' => 0, 'correct' => 0];
            $totals[$attempt->userId]['answered']++;
            $totals[$attempt->userId]['correct'] += (int) $attempt->correct;

            $perItem[$attempt->userId][$attempt->itemId] ??= ['answered' => 0, 'correct' => 0];
            $perItem[$attempt->userId][$attempt->itemId]['answered']++;
            $perItem[$attempt->userId][$attempt->itemId]['correct'] += (int) $attempt->correct;
        }

        uasort($keys, fn (array $a, array $b): int => $a <=> $b);

        $figures = [];
        foreach ($keys as $key => [$itemId, $itemVersion]) {
            $learners = $byKey[$key];
            $count = count($learners);
            $correct = count(array_filter($learners));

            if ($count < $this->minimumGroup) {
                $figures[] = new ItemFigures($itemId, $itemVersion, $count, $correct, true, null, null, 0, self::NOTE_SUPPRESSED);

                continue;
            }

            /** @var list<array{0: bool, 1: float}> $pairs */
            $pairs = [];
            foreach ($learners as $userId => $isCorrect) {
                $own = $perItem[$userId][$itemId];
                $answered = $totals[$userId]['answered'] - $own['answered'];
                if ($answered > 0) {
                    $pairs[] = [$isCorrect, ($totals[$userId]['correct'] - $own['correct']) / $answered];
                }
            }

            [$discrimination, $note] = $this->discrimination($pairs);

            $figures[] = new ItemFigures(
                $itemId,
                $itemVersion,
                $count,
                $correct,
                false,
                intdiv(2000 * $correct + $count, 2 * $count),
                $discrimination,
                count($pairs),
                $note,
            );
        }

        return $figures;
    }

    /**
     * @param  list<array{0: bool, 1: float}>  $pairs  (correct here, rest score)
     * @return array{0: int|null, 1: string|null}
     */
    private function discrimination(array $pairs): array
    {
        $n = count($pairs);
        if ($n < $this->minimumGroup) {
            return [null, self::NOTE_TOO_FEW_WITH_OTHER_ITEMS];
        }

        $right = array_values(array_map(fn (array $pair): float => $pair[1], array_filter($pairs, fn (array $pair): bool => $pair[0])));
        $wrong = array_values(array_map(fn (array $pair): float => $pair[1], array_filter($pairs, fn (array $pair): bool => ! $pair[0])));

        if ($right === [] || $wrong === []) {
            return [null, self::NOTE_NO_VARIATION];
        }

        $scores = [...$right, ...$wrong];
        $mean = array_sum($scores) / $n;
        $variance = array_sum(array_map(fn (float $score): float => ($score - $mean) ** 2, $scores)) / $n;

        if ($variance < 1e-12) {
            return [null, self::NOTE_EQUAL_OTHER_SCORES];
        }

        $p = count($right) / $n;
        $r = (array_sum($right) / count($right) - array_sum($wrong) / count($wrong)) / sqrt($variance) * sqrt($p * (1 - $p));

        return [max(-1000, min(1000, (int) round($r * 1000))), null];
    }
}
