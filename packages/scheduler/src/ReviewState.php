<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * Scheduling state of one learner and one item.
 *
 * The ease factor is kept in exact hundredths (250 = 2.50) so that repeated
 * updates never accumulate floating-point error and replaying the same review
 * history always gives the same state.
 */
final readonly class ReviewState
{
    public const INITIAL_EASE_HUNDREDTHS = 250;

    public const MINIMUM_EASE_HUNDREDTHS = 130;

    public function __construct(
        public int $repetitions,
        public int $intervalDays,
        public int $easeHundredths,
        public ?StudyDay $dueOn,
        public ?StudyDay $lastReviewedOn,
        public int $reviewCount,
    ) {
        if ($repetitions < 0 || $intervalDays < 0 || $reviewCount < 0) {
            throw new InvalidReviewInput('Repetitions, interval and review count cannot be negative.');
        }

        if ($easeHundredths < self::MINIMUM_EASE_HUNDREDTHS) {
            throw new InvalidReviewInput(sprintf('The ease factor cannot be below 1.30, got %s.', self::formatEase($easeHundredths)));
        }

        if (($dueOn === null) !== ($lastReviewedOn === null) || ($reviewCount === 0) !== ($lastReviewedOn === null)) {
            throw new InvalidReviewInput('A state has a due date and last review exactly when it has reviews.');
        }
    }

    /**
     * The state of an item the learner has never reviewed.
     */
    public static function initial(): self
    {
        return new self(0, 0, self::INITIAL_EASE_HUNDREDTHS, null, null, 0);
    }

    /**
     * The ease factor as a decimal string, e.g. "2.50".
     */
    public function easeFactor(): string
    {
        return self::formatEase($this->easeHundredths);
    }

    public function isNew(): bool
    {
        return $this->reviewCount === 0;
    }

    /**
     * Whether the item should be shown on the given study day. New items are always due.
     */
    public function isDueOn(StudyDay $day): bool
    {
        return $this->dueOn === null || ! $this->dueOn->isAfter($day);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{repetitions: int, intervalDays: int, ease: string, dueOn: string|null, lastReviewedOn: string|null, reviewCount: int}
     */
    public function toArray(): array
    {
        return [
            'repetitions' => $this->repetitions,
            'intervalDays' => $this->intervalDays,
            'ease' => $this->easeFactor(),
            'dueOn' => $this->dueOn?->toString(),
            'lastReviewedOn' => $this->lastReviewedOn?->toString(),
            'reviewCount' => $this->reviewCount,
        ];
    }

    private static function formatEase(int $hundredths): string
    {
        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
