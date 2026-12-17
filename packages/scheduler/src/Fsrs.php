<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * FSRS-6 (Free Spaced Repetition Scheduler) on study days.
 *
 * It follows the open-source reference implementation py-fsrs with default
 * parameters, desired retention 0.9, a 36,500-day cap, no learning or
 * relearning steps and no fuzzing (tests/fixtures/fsrs-reference.json is
 * produced by that implementation and checked by FsrsReferenceTest):
 *
 * - Grades map to FSRS ratings: 0–2 Again, 3 Hard, 4 Good, 5 Easy.
 * - The first review sets stability to the rating's initial value and
 *   difficulty to w4 − e^(w5·(rating − 1)) + 1, clamped to 1–10.
 * - Later reviews on the same study day use the short-term stability
 *   formula; reviews on a later day use the recall or forget formula with
 *   the retrievability after the elapsed whole study days.
 * - Difficulty moves by −w6·(rating − 3), damped towards 10, then reverts
 *   towards the initial Easy difficulty by w7.
 * - The interval is the stability scaled to the desired retention, rounded
 *   half to even like the reference, at least 1 and at most 36,500 days.
 *
 * Unlike SM-2, when a review happens matters: late successful reviews raise
 * stability more, early ones less. Stability and difficulty are rounded to
 * millionths after each review ({@see FsrsMemory}).
 */
final class Fsrs implements Scheduler
{
    public const ALGORITHM = 'fsrs';

    /**
     * Default FSRS-6 parameters w0–w20.
     */
    public const PARAMETERS = [
        0.212, 1.2931, 2.3065, 8.2956, 6.4133, 0.8334, 3.0194, 0.001, 1.8722, 0.1666, 0.796,
        1.4835, 0.0614, 0.2629, 1.6483, 0.6014, 1.8729, 0.5425, 0.0912, 0.0658, 0.1542,
    ];

    public const DESIRED_RETENTION = 0.9;

    public const MAX_INTERVAL_DAYS = 36500;

    private const AGAIN = 1;

    private const HARD = 2;

    private const GOOD = 3;

    private const EASY = 4;

    private readonly float $decay;

    private readonly float $factor;

    public function __construct()
    {
        $this->decay = -self::PARAMETERS[20];
        $this->factor = 0.9 ** (1 / $this->decay) - 1;
    }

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

        $rating = self::rating($review->grade);

        if ($state->isNew()) {
            $stability = max(self::PARAMETERS[$rating - 1], 0.001);
            $difficulty = self::clampDifficulty($this->initialDifficulty($rating));
        } else {
            $memory = $state->memory
                ?? throw new InvalidReviewInput('This state was not scheduled by FSRS: it has no stability or difficulty.');
            $elapsedDays = $state->lastReviewedOn?->daysUntil($review->reviewedOn) ?? 0;

            $stability = $elapsedDays < 1
                ? $this->shortTermStability($memory->stability(), $rating)
                : $this->nextStability($memory, $this->retrievability($elapsedDays, $memory->stability()), $rating);
            $difficulty = $this->nextDifficulty($memory->difficulty(), $rating);
        }

        $memory = FsrsMemory::fromFloats($stability, $difficulty);
        $interval = $this->nextInterval($memory->stability());

        return new ReviewState(
            repetitions: $review->grade->isCorrect() ? $state->repetitions + 1 : 0,
            intervalDays: $interval,
            easeHundredths: $state->easeHundredths,
            dueOn: $review->reviewedOn->addDays($interval),
            lastReviewedOn: $review->reviewedOn,
            reviewCount: $state->reviewCount + 1,
            memory: $memory,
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
     * The FSRS rating (1 Again … 4 Easy) for a grade.
     */
    public static function rating(Grade $grade): int
    {
        return match ($grade) {
            Grade::Blackout, Grade::Incorrect, Grade::IncorrectButFamiliar => self::AGAIN,
            Grade::CorrectWithDifficulty => self::HARD,
            Grade::CorrectAfterHesitation => self::GOOD,
            Grade::Perfect => self::EASY,
        };
    }

    /**
     * Probability of recall after the given whole days at this stability.
     */
    public function retrievability(int $elapsedDays, float $stability): float
    {
        return (1 + $this->factor * max(0, $elapsedDays) / $stability) ** $this->decay;
    }

    public function nextInterval(float $stability): int
    {
        $days = ($stability / $this->factor) * ((self::DESIRED_RETENTION ** (1 / $this->decay)) - 1);

        return min(self::MAX_INTERVAL_DAYS, max(1, (int) round($days, 0, PHP_ROUND_HALF_EVEN)));
    }

    private function initialDifficulty(int $rating): float
    {
        return self::PARAMETERS[4] - (M_E ** (self::PARAMETERS[5] * ($rating - 1))) + 1;
    }

    private function shortTermStability(float $stability, int $rating): float
    {
        $increase = (M_E ** (self::PARAMETERS[17] * ($rating - 3 + self::PARAMETERS[18])))
            * ($stability ** -self::PARAMETERS[19]);

        if ($rating !== self::AGAIN) {
            $increase = max($increase, 1.0);
        }

        return max($stability * $increase, 0.001);
    }

    private function nextDifficulty(float $difficulty, int $rating): float
    {
        $delta = -(self::PARAMETERS[6] * ($rating - 3));
        $damped = $difficulty + (10.0 - $difficulty) * $delta / 9.0;
        $reverted = self::PARAMETERS[7] * $this->initialDifficulty(self::EASY) + (1 - self::PARAMETERS[7]) * $damped;

        return self::clampDifficulty($reverted);
    }

    private function nextStability(FsrsMemory $memory, float $retrievability, int $rating): float
    {
        $stability = $memory->stability();
        $difficulty = $memory->difficulty();
        $w = self::PARAMETERS;

        if ($rating === self::AGAIN) {
            $longTerm = $w[11]
                * ($difficulty ** -$w[12])
                * ((($stability + 1) ** $w[13]) - 1)
                * (M_E ** ((1 - $retrievability) * $w[14]));
            $shortTerm = $stability / (M_E ** ($w[17] * $w[18]));
            $next = min($longTerm, $shortTerm);
        } else {
            $hardPenalty = $rating === self::HARD ? $w[15] : 1;
            $easyBonus = $rating === self::EASY ? $w[16] : 1;
            $next = $stability * (1
                + (M_E ** $w[8])
                * (11 - $difficulty)
                * ($stability ** -$w[9])
                * ((M_E ** ((1 - $retrievability) * $w[10])) - 1)
                * $hardPenalty
                * $easyBonus);
        }

        return max($next, 0.001);
    }

    private static function clampDifficulty(float $difficulty): float
    {
        return min(max($difficulty, 1.0), 10.0);
    }
}
