<?php

declare(strict_types=1);

namespace App\Actions\Reviews;

use RuntimeException;

/**
 * The answer was given against an older state of the card, e.g. the same
 * card was already answered in another tab. Nothing is stored.
 */
final class StaleReviewState extends RuntimeException
{
    public function __construct(public readonly int $currentVersion)
    {
        parent::__construct(sprintf('The card was already answered; its state is now at version %d.', $currentVersion));
    }
}
