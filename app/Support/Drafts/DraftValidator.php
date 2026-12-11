<?php

declare(strict_types=1);

namespace App\Support\Drafts;

use App\Enums\DraftProblem;
use App\Enums\ItemOrigin;
use App\Enums\ItemType;
use App\Models\Course;
use App\Models\SourceSection;
use App\Support\Items\ItemContentValidator;
use App\Support\Materials\TextHash;
use Illuminate\Validation\ValidationException;

/**
 * Checks one proposal from the drafting model, which is untrusted input:
 *
 * - shape: every field present with the right type ({@see DraftProblem::Malformed});
 * - the type was requested;
 * - `quote_start` + the quote's length stay inside the section, and the
 *   section text at that position is exactly the quote;
 * - the content rules manual items follow ({@see ItemContentValidator}):
 *   an answer key among the choices, distinct distractors, valid gaps,
 *   distinct accepted answers, the span re-read against the section hash;
 * - the prompt is not a near-duplicate of the course's items or drafts.
 *
 * Every broken rule is reported, so invalid drafts can be audited.
 */
final class DraftValidator
{
    public function __construct(private readonly ItemContentValidator $content) {}

    /**
     * @param  list<ItemType>  $requested
     */
    public function check(Course $course, SourceSection $section, string $sectionText, array $requested, mixed $candidate, NearDuplicates $duplicates): CheckedDraft
    {
        if (! self::wellFormed($candidate)) {
            return new CheckedDraft(null, null, [self::problem(DraftProblem::Malformed)]);
        }

        /** @var array{type: string, prompt: string, choices: list<string>, correct_choice: int|null, accepted_answers: list<string>, quote: string, quote_start: int} $candidate */
        $type = ItemType::from($candidate['type']);
        $problems = [];

        if (! in_array($type, $requested, true)) {
            $problems[] = self::problem(DraftProblem::TypeNotRequested);
        }

        $span = $this->span($section, $sectionText, $candidate['quote'], $candidate['quote_start'], $problems);

        $input = [
            'prompt' => $candidate['prompt'],
            'choices' => $candidate['choices'],
            'correct_choice' => $candidate['correct_choice'],
            'accepted_answers' => $candidate['accepted_answers'],
            'source' => $span === null ? null : ['section_id' => $section->id, 'start' => $span['start'], 'end' => $span['end']],
        ];

        try {
            $columns = $this->content->validate($course, $type, $span === null ? ItemOrigin::Manual : ItemOrigin::Ai, $input);
            if ($span !== null) {
                $span['hash'] = (string) $columns['span_hash'];
            }
        } catch (ValidationException $exception) {
            $span = null;
            foreach (self::contentProblems($exception) as $problem) {
                $problems[] = $problem;
            }
        }

        $duplicate = $duplicates->match($candidate['prompt']);
        if ($duplicate !== null) {
            $problems[] = ['rule' => DraftProblem::NearDuplicate->value, 'message' => __('Nearly the same as :other.', ['other' => $duplicate])];
        }

        return new CheckedDraft($type, $problems === [] ? $span : null, $problems);
    }

    /**
     * @param  list<array{rule: string, message: string}>  $problems
     * @return array{start: int, end: int, hash: string}|null
     */
    private function span(SourceSection $section, string $sectionText, string $quote, int $quoteStart, array &$problems): ?array
    {
        $length = mb_strlen($quote, 'UTF-8');

        if ($length === 0 || $quoteStart + $length > mb_strlen($sectionText, 'UTF-8')) {
            $problems[] = self::problem(DraftProblem::SpanOutOfRange);

            return null;
        }

        if (mb_substr($sectionText, $quoteStart, $length, 'UTF-8') !== $quote) {
            $problems[] = self::problem(DraftProblem::SpanMismatch);

            return null;
        }

        $start = $section->start + $quoteStart;

        return ['start' => $start, 'end' => $start + $length, 'hash' => TextHash::of($quote)];
    }

    private static function wellFormed(mixed $candidate): bool
    {
        if (! is_array($candidate)) {
            return false;
        }

        $strings = fn (mixed $value): bool => is_array($value) && array_is_list($value)
            && array_reduce($value, fn (bool $ok, mixed $entry): bool => $ok && is_string($entry), true);

        return is_string($candidate['type'] ?? null) && ItemType::tryFrom($candidate['type']) !== null
            && is_string($candidate['prompt'] ?? null)
            && $strings($candidate['choices'] ?? null)
            && array_key_exists('correct_choice', $candidate) && ($candidate['correct_choice'] === null || is_int($candidate['correct_choice']))
            && $strings($candidate['accepted_answers'] ?? null)
            && is_string($candidate['quote'] ?? null)
            && is_int($candidate['quote_start'] ?? null) && $candidate['quote_start'] >= 0;
    }

    /**
     * Maps the content validator's field errors onto draft rules, one
     * entry per rule with its first message.
     *
     * @return list<array{rule: string, message: string}>
     */
    private static function contentProblems(ValidationException $exception): array
    {
        $problems = [];

        foreach ($exception->errors() as $field => $messages) {
            $rule = match (true) {
                $field === 'correct_choice' => DraftProblem::AnswerKey,
                str_starts_with($field, 'choices') => DraftProblem::Choices,
                str_starts_with($field, 'accepted_answers') => DraftProblem::AcceptedAnswers,
                str_starts_with($field, 'source') => DraftProblem::SpanOutOfRange,
                default => DraftProblem::Prompt,
            };

            $problems[$rule->value] ??= ['rule' => $rule->value, 'message' => (string) ($messages[0] ?? $rule->label())];
        }

        return array_values($problems);
    }

    /**
     * @return array{rule: string, message: string}
     */
    private static function problem(DraftProblem $problem): array
    {
        return ['rule' => $problem->value, 'message' => $problem->label()];
    }
}
