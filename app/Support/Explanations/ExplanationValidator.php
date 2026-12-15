<?php

declare(strict_types=1);

namespace App\Support\Explanations;

use App\Enums\ExplanationProblem;

/**
 * Checks a model's explanation before any learner sees it:
 *
 * - shape: `covered` is a boolean, `explanation` and `quote` are strings;
 * - `covered: false` is the "not covered" fallback (other fields ignored);
 * - the explanation is 1 to `studyloop.ai.max_explanation_characters`
 *   characters of plain text: no links, markup or control/format
 *   characters (material may carry injected instructions; a link in an
 *   explanation would be the model following them);
 * - the quote is at least `studyloop.ai.min_quote_characters` long (or
 *   the whole passage, when that is shorter) and appears character for
 *   character inside the passage. Its offset is found here; the model is
 *   never asked for one.
 */
final class ExplanationValidator
{
    private const CONTENT = '~https?://|www\.|mailto:|<\s*[a-z/!?]|\]\s*\(|[^\P{Cc}\n]|\p{Cf}~iu';

    public function check(mixed $answer, string $passage): CheckedExplanation
    {
        if (! is_array($answer) || ! is_bool($answer['covered'] ?? null)
            || ! is_string($answer['explanation'] ?? null) || ! is_string($answer['quote'] ?? null)) {
            return CheckedExplanation::invalid([ExplanationProblem::Malformed]);
        }

        if ($answer['covered'] === false) {
            return CheckedExplanation::notCovered();
        }

        $problems = [];
        $explanation = trim($answer['explanation']);
        $length = mb_strlen($explanation, 'UTF-8');

        if ($length === 0 || $length > max(1, (int) config('studyloop.ai.max_explanation_characters'))) {
            $problems[] = ExplanationProblem::ExplanationLength;
        }

        if (preg_match(self::CONTENT, $explanation) !== 0) {
            $problems[] = ExplanationProblem::ExplanationContent;
        }

        $quote = trim($answer['quote']);
        $minimum = min(max(1, (int) config('studyloop.ai.min_quote_characters')), max(1, mb_strlen(trim($passage), 'UTF-8')));
        $offset = false;

        if (mb_strlen($quote, 'UTF-8') < $minimum) {
            $problems[] = ExplanationProblem::QuoteTooShort;
        } else {
            $offset = mb_strpos($passage, $quote, 0, 'UTF-8');
            if ($offset === false) {
                $problems[] = ExplanationProblem::QuoteNotInSpan;
            }
        }

        if ($problems !== [] || $offset === false) {
            return CheckedExplanation::invalid($problems);
        }

        return CheckedExplanation::usable($explanation, $quote, $offset);
    }
}
