<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * Classic SM-2 with integer arithmetic.
 *
 * - After every review the ease becomes
 *   ease + 0.1 − (5 − q) × (0.08 + (5 − q) × 0.02), never below 1.30.
 *   In hundredths that is 10 − (5 − q) × (8 + 2 × (5 − q)), always a whole number.
 * - A miss (grade < 3) resets repetitions to 0 and the interval to 1 day.
 * - A correct answer adds a repetition: 1 day for the first, 6 for the second,
 *   then the previous interval × the new ease, rounded half up, capped at
 *   MAX_INTERVAL_DAYS.
 * - The item is due on the review's study day plus the interval. When the
 *   review happens (early, late, twice a day) does not change the interval.
 */
final class Sm2 implements Scheduler
{
    public const ALGORITHM = 'sm2';

    public const FIRST_INTERVAL_DAYS = 1;

    public const SECOND_INTERVAL_DAYS = 6;

    public const MAX_INTERVAL_DAYS = 36500;

    public function algorithm(): string
    {
        return self::ALGORITHM;
    }

    public function review(ReviewState $state, Review $review): ReviewState
    {
        if ($state->lastReviewedOn !== null && $review->reviewedOn->isBefore($state->lastReviewedOn)) {
            throw new InvalidReviewInput(sprintf(
                'A review on %s cannot follow the review on %s.',
                $review->reviewedOn->toString(),
                $state->lastReviewedOn->toString(),
            ));
        }

        $ease = self::nextEase($state->easeHundredths, $review->grade);

        if ($review->grade->isCorrect()) {
            $repetitions = $state->repetitions + 1;
            $interval = match ($repetitions) {
                1 => self::FIRST_INTERVAL_DAYS,
                2 => self::SECOND_INTERVAL_DAYS,
                default => min(self::MAX_INTERVAL_DAYS, intdiv($state->intervalDays * $ease + 50, 100)),
            };
        } else {
            $repetitions = 0;
            $interval = self::FIRST_INTERVAL_DAYS;
        }

        return new ReviewState(
            repetitions: $repetitions,
            intervalDays: $interval,
            easeHundredths: $ease,
            dueOn: $review->reviewedOn->addDays($interval),
            lastReviewedOn: $review->reviewedOn,
            reviewCount: $state->reviewCount + 1,
        );
    }

    public function replay(iterable $reviews): ReviewState
    {
        $state = ReviewState::initial();

        foreach ($reviews as $review) {
            $state = $this->review($state, $review);
        }

        return $state;
    }

    /**
     * The ease after a review, in hundredths.
     */
    public static function nextEase(int $easeHundredths, Grade $grade): int
    {
        $shortfall = 5 - $grade->value;

        return max(
            ReviewState::MINIMUM_EASE_HUNDREDTHS,
            $easeHundredths + 10 - $shortfall * (8 + 2 * $shortfall),
        );
    }
}
