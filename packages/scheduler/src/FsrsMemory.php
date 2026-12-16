<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * FSRS memory state of one learner and one item: stability (days until
 * recall probability falls to 90 %) and difficulty (1–10).
 *
 * Both are kept as whole millionths, rounded half away from zero after every
 * review, so the state stores exactly in integer columns and replaying a
 * history always gives the same values.
 */
final readonly class FsrsMemory
{
    public const SCALE = 1_000_000;

    public const MINIMUM_STABILITY_MICRODAYS = 1_000;

    public const MINIMUM_DIFFICULTY_MILLIONTHS = 1_000_000;

    public const MAXIMUM_DIFFICULTY_MILLIONTHS = 10_000_000;

    public function __construct(
        public int $stabilityMicrodays,
        public int $difficultyMillionths,
    ) {
        if ($stabilityMicrodays < self::MINIMUM_STABILITY_MICRODAYS) {
            throw new InvalidReviewInput(sprintf('FSRS stability cannot be below 0.001 days, got %d millionths.', $stabilityMicrodays));
        }

        if ($difficultyMillionths < self::MINIMUM_DIFFICULTY_MILLIONTHS || $difficultyMillionths > self::MAXIMUM_DIFFICULTY_MILLIONTHS) {
            throw new InvalidReviewInput(sprintf('FSRS difficulty must be between 1 and 10, got %d millionths.', $difficultyMillionths));
        }
    }

    public static function fromFloats(float $stability, float $difficulty): self
    {
        return new self(
            max(self::MINIMUM_STABILITY_MICRODAYS, (int) round($stability * self::SCALE)),
            min(self::MAXIMUM_DIFFICULTY_MILLIONTHS, max(self::MINIMUM_DIFFICULTY_MILLIONTHS, (int) round($difficulty * self::SCALE))),
        );
    }

    public function stability(): float
    {
        return $this->stabilityMicrodays / self::SCALE;
    }

    public function difficulty(): float
    {
        return $this->difficultyMillionths / self::SCALE;
    }

    /**
     * @return array{stability: string, difficulty: string}
     */
    public function toArray(): array
    {
        return [
            'stability' => self::format($this->stabilityMicrodays),
            'difficulty' => self::format($this->difficultyMillionths),
        ];
    }

    private static function format(int $millionths): string
    {
        return sprintf('%d.%06d', intdiv($millionths, self::SCALE), $millionths % self::SCALE);
    }
}
