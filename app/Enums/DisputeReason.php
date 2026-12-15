<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a learner disputes a card.
 */
enum DisputeReason: string
{
    case AnswerKeyWrong = 'answer_key_wrong';
    case QuestionUnclear = 'question_unclear';
    case NotInMaterial = 'not_in_material';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::AnswerKeyWrong => __('My answer should count / the answer key is wrong'),
            self::QuestionUnclear => __('The question is unclear'),
            self::NotInMaterial => __('This is not in the course material'),
            self::Other => __('Something else'),
        };
    }

    /**
     * "Something else" says nothing on its own, so it needs a note.
     */
    public function needsNote(): bool
    {
        return $this === self::Other;
    }
}
