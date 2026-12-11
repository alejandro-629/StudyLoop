<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * A validation rule a drafted item broke. Drafts with any problem are
 * stored as `invalid` and can never be accepted.
 */
enum DraftProblem: string
{
    case Malformed = 'malformed';
    case TooMany = 'too_many';
    case TypeNotRequested = 'type_not_requested';
    case Prompt = 'prompt';
    case Choices = 'choices';
    case AnswerKey = 'answer_key';
    case AcceptedAnswers = 'accepted_answers';
    case SpanOutOfRange = 'span_out_of_range';
    case SpanMismatch = 'span_mismatch';
    case NearDuplicate = 'near_duplicate';

    public function label(): string
    {
        return match ($this) {
            self::Malformed => __('Fields are missing or have the wrong type.'),
            self::TooMany => __('More drafts than requested.'),
            self::TypeNotRequested => __('An item type that was not requested.'),
            self::Prompt => __('The prompt (or its cloze gaps) is invalid.'),
            self::Choices => __('Choices are missing, empty or repeated.'),
            self::AnswerKey => __('The answer key does not point at exactly one choice.'),
            self::AcceptedAnswers => __('Accepted answers are missing or repeated.'),
            self::SpanOutOfRange => __('The cited passage lies outside the section.'),
            self::SpanMismatch => __('The quoted passage is not the text at the cited position.'),
            self::NearDuplicate => __('Nearly the same as an existing item or draft.'),
        };
    }
}
