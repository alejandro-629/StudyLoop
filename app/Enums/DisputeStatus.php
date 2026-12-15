<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * open → resolved (the learner was right) or rejected (the card stands).
 * Both decisions are final.
 */
enum DisputeStatus: string
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Open => __('Waiting for a decision'),
            self::Resolved => __('Upheld'),
            self::Rejected => __('Not upheld'),
        };
    }
}
