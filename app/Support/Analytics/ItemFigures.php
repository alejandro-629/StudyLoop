<?php

declare(strict_types=1);

namespace App\Support\Analytics;

/**
 * Statistics of one item version, as computed by {@see ItemStatisticsCalculator}.
 */
final readonly class ItemFigures
{
    public function __construct(
        public int $itemId,
        public int $itemVersion,
        public int $learners,
        public int $firstCorrect,
        public bool $suppressed,
        public ?int $difficultyPermille,
        public ?int $discriminationMilli,
        public int $discriminationLearners,
        public ?string $discriminationNote,
    ) {}
}
