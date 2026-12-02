<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an item's current content stands. `published` means this exact
 * version of the item is in at least one published deck version; editing
 * it moves it back to `draft` until a deck is published again.
 * `in_review` is used by AI drafts awaiting an instructor decision.
 */
enum ItemStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Published = 'published';
    case Retired = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::InReview => __('In review'),
            self::Published => __('Published'),
            self::Retired => __('Retired'),
        };
    }
}
