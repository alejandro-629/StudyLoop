<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * `pending` drafts wait for an instructor; `invalid` ones broke a rule and
 * can only be read. Accepting creates a draft item in the bank, which
 * still has to be published in a deck before learners see it.
 */
enum DraftStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Invalid = 'invalid';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Waiting for review'),
            self::Accepted => __('Accepted'),
            self::Rejected => __('Rejected'),
            self::Invalid => __('Refused by validation'),
        };
    }
}
