<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Rules a model's explanation must pass before a learner sees it.
 */
enum ExplanationProblem: string
{
    // Not an object with `covered` (bool), `explanation` and `quote` (strings).
    case Malformed = 'malformed';
    // Empty, or longer than `studyloop.ai.max_explanation_characters`.
    case ExplanationLength = 'explanation_length';
    // Links, markup or control characters in the explanation.
    case ExplanationContent = 'explanation_content';
    // Shorter than the minimum quote length (or the whole span, if shorter).
    case QuoteTooShort = 'quote_too_short';
    // Not found character for character inside the item's span.
    case QuoteNotInSpan = 'quote_not_in_span';

    public function label(): string
    {
        return match ($this) {
            self::Malformed => __('The answer was not in the explanation format.'),
            self::ExplanationLength => __('The explanation was empty or too long.'),
            self::ExplanationContent => __('The explanation contained links, markup or control characters.'),
            self::QuoteTooShort => __('The quote was too short to show where the answer comes from.'),
            self::QuoteNotInSpan => __('The quote is not part of the passage the item cites.'),
        };
    }
}
