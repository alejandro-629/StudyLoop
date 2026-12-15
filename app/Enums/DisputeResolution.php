<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the TA, instructor or org admin decided. The first two uphold the
 * dispute, the last two reject it; {@see self::status()}.
 */
enum DisputeResolution: string
{
    // The item is retired at once and leaves every learner's queue.
    case RetireItem = 'retire_item';
    // The item stays; an instructor corrects it and publishes again.
    case NeedsCorrection = 'needs_correction';
    case AnswerStands = 'answer_stands';
    case OutOfScope = 'out_of_scope';

    public function label(): string
    {
        return match ($this) {
            self::RetireItem => __('Upheld: retire the card'),
            self::NeedsCorrection => __('Upheld: the card needs a correction'),
            self::AnswerStands => __('Not upheld: the answer key is right'),
            self::OutOfScope => __('Not upheld: not a problem with the card'),
        };
    }

    public function status(): DisputeStatus
    {
        return match ($this) {
            self::RetireItem, self::NeedsCorrection => DisputeStatus::Resolved,
            self::AnswerStands, self::OutOfScope => DisputeStatus::Rejected,
        };
    }
}
