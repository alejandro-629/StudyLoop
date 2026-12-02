<?php

declare(strict_types=1);

namespace App\Enums;

enum ItemType: string
{
    case MultipleChoice = 'multiple_choice';
    case Cloze = 'cloze';
    case ShortAnswer = 'short_answer';

    public function label(): string
    {
        return match ($this) {
            self::MultipleChoice => __('Multiple choice'),
            self::Cloze => __('Cloze'),
            self::ShortAnswer => __('Short answer'),
        };
    }
}
