<?php

declare(strict_types=1);

namespace App\Support\Analytics;

/**
 * A learner's first answer to one item version in a cohort.
 */
final readonly class FirstAttempt
{
    public function __construct(
        public int $userId,
        public int $itemId,
        public int $itemVersion,
        public bool $correct,
    ) {}
}
