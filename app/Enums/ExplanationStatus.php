<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a cached "Why?" explanation stands.
 */
enum ExplanationStatus: string
{
    // Queued on the `ai` queue (or waiting for a retry).
    case Pending = 'pending';
    // Written, checked and quoting the item's span.
    case Ready = 'ready';
    // The span cannot explain the answer, or the item cites no source.
    case NotCovered = 'not_covered';
    // Nothing usable; see the failure reason.
    case Failed = 'failed';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
