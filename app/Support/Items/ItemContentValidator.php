<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\ItemOrigin;
use App\Enums\ItemType;
use App\Enums\MaterialStatus;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Support\Materials\SectionHashMismatch;
use App\Support\Materials\TextHash;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Checks authoring input for one item and turns it into the columns
 * stored on `items`. Every problem is reported at once, keyed by field:
 *
 * - `prompt`: 1–2,000 characters after trimming.
 * - multiple choice: 2–6 distinct non-empty `choices` (compared with
 *   {@see AnswerNormalizer}) and a `correct_choice` index among them, so
 *   exactly one choice is correct.
 * - cloze: 1–5 `{{gap}}` markers in the prompt, each with 1–5 distinct
 *   alternatives; no stray braces; no choices or accepted answers.
 * - short answer: 1–10 distinct `accepted_answers` that still say
 *   something after normalization.
 * - `source` (required for AI items): a span inside one section of a
 *   parsed material version of the same course, whose text still matches
 *   the section hash and is not blank.
 */
final class ItemContentValidator
{
    public const MAX_PROMPT = 2000;

    public const MAX_CHOICE = 300;

    public const MAX_ANSWER = 200;

    public const MAX_SPAN = 2000;

    /** @var array<string, list<string>> */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $input
     * @return array{type: ItemType, prompt: string, choices: list<string>|null, answer: array<string, mixed>, source_section_id: int|null, span_start: int|null, span_end: int|null, span_hash: string|null}
     *
     * @throws ValidationException
     */
    public function validate(Course $course, ItemType $type, ItemOrigin $origin, array $input): array
    {
        $this->errors = [];

        $prompt = $this->text($input['prompt'] ?? null);
        if ($prompt === '') {
            $this->fail('prompt', __('Write a prompt.'));
        } elseif (mb_strlen($prompt, 'UTF-8') > self::MAX_PROMPT) {
            $this->fail('prompt', __('The prompt may have at most :max characters.', ['max' => self::MAX_PROMPT]));
        }

        $choices = null;
        $answer = [];

        switch ($type) {
            case ItemType::MultipleChoice:
                $this->rejectPresent($input, 'accepted_answers', __('Accepted answers are only used by short-answer items.'));
                [$choices, $answer] = $this->multipleChoice($input);
                break;
            case ItemType::Cloze:
                $this->rejectPresent($input, 'choices', __('Choices are only used by multiple-choice items.'));
                $this->rejectPresent($input, 'accepted_answers', __('Cloze answers are written inside the {{gaps}} of the prompt.'));
                $answer = $this->cloze($prompt);
                break;
            case ItemType::ShortAnswer:
                $this->rejectPresent($input, 'choices', __('Choices are only used by multiple-choice items.'));
                $answer = $this->shortAnswer($input);
                break;
        }

        $source = $this->source($course, $origin, $input['source'] ?? null);

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return [
            'type' => $type,
            'prompt' => $prompt,
            'choices' => $choices,
            'answer' => $answer,
            'source_section_id' => $source['section_id'] ?? null,
            'span_start' => $source['start'] ?? null,
            'span_end' => $source['end'] ?? null,
            'span_hash' => $source['hash'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: list<string>|null, 1: array<string, mixed>}
     */
    private function multipleChoice(array $input): array
    {
        $raw = $input['choices'] ?? null;
        if (! is_array($raw) || ! array_is_list($raw)) {
            $this->fail('choices', __('List between 2 and 6 choices.'));

            return [null, []];
        }

        $choices = [];
        $seen = [];
        foreach ($raw as $index => $choice) {
            $text = $this->text($choice);
            $choices[] = $text;

            if ($text === '') {
                $this->fail("choices.{$index}", __('Choices cannot be empty.'));

                continue;
            }
            if (mb_strlen($text, 'UTF-8') > self::MAX_CHOICE) {
                $this->fail("choices.{$index}", __('A choice may have at most :max characters.', ['max' => self::MAX_CHOICE]));
            }

            $key = AnswerNormalizer::normalize($text);
            if (isset($seen[$key])) {
                $this->fail("choices.{$index}", __('This choice repeats choice :n.', ['n' => $seen[$key] + 1]));
            } else {
                $seen[$key] = $index;
            }
        }

        if (count($choices) < 2 || count($choices) > 6) {
            $this->fail('choices', __('List between 2 and 6 choices.'));
        }

        $correct = $input['correct_choice'] ?? null;
        if (is_string($correct) && preg_match('/^\d+$/', $correct) === 1) {
            $correct = (int) $correct;
        }
        if (! is_int($correct) || $correct < 0 || $correct >= count($choices)) {
            $this->fail('correct_choice', __('Mark the one correct choice.'));

            return [$choices, []];
        }

        return [$choices, ['correct_index' => $correct]];
    }

    /**
     * @return array<string, mixed>
     */
    private function cloze(string $prompt): array
    {
        if ($prompt === '') {
            return [];
        }

        if (ClozeText::hasStrayBraces($prompt)) {
            $this->fail('prompt', __('Every gap must be written as {{answer}}; unmatched or nested braces were found.'));

            return [];
        }

        $gaps = ClozeText::gaps($prompt);
        if ($gaps === [] || count($gaps) > 5) {
            $this->fail('prompt', __('A cloze prompt needs between 1 and 5 {{gaps}}.'));

            return [];
        }

        $blanks = [];
        foreach ($gaps as $index => $gap) {
            $alternatives = ClozeText::alternatives($gap);
            $number = $index + 1;

            if (count($alternatives) > 5) {
                $this->fail('prompt', __('Gap :n has more than 5 alternatives.', ['n' => $number]));
            }

            $seen = [];
            foreach ($alternatives as $alternative) {
                $key = AnswerNormalizer::normalize($alternative);
                if ($key === '') {
                    $this->fail('prompt', __('Gap :n has an empty answer.', ['n' => $number]));
                } elseif (mb_strlen($alternative, 'UTF-8') > self::MAX_ANSWER) {
                    $this->fail('prompt', __('Gap :n has an answer longer than :max characters.', ['n' => $number, 'max' => self::MAX_ANSWER]));
                } elseif (isset($seen[$key])) {
                    $this->fail('prompt', __('Gap :n lists the same answer twice.', ['n' => $number]));
                }
                $seen[$key] = true;
            }

            $blanks[] = $alternatives;
        }

        return ['blanks' => $blanks];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function shortAnswer(array $input): array
    {
        $raw = $input['accepted_answers'] ?? null;
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > 10) {
            $this->fail('accepted_answers', __('List between 1 and 10 accepted answers.'));

            return [];
        }

        $accepted = [];
        $seen = [];
        foreach ($raw as $index => $answer) {
            $text = $this->text($answer);
            $key = AnswerNormalizer::normalize($text);

            if ($key === '') {
                $this->fail("accepted_answers.{$index}", __('An accepted answer must contain letters or digits.'));

                continue;
            }
            if (mb_strlen($text, 'UTF-8') > self::MAX_ANSWER) {
                $this->fail("accepted_answers.{$index}", __('An accepted answer may have at most :max characters.', ['max' => self::MAX_ANSWER]));
            }
            if (isset($seen[$key])) {
                $this->fail("accepted_answers.{$index}", __('This answer is the same as answer :n once case, accents and punctuation are ignored.', ['n' => $seen[$key] + 1]));

                continue;
            }

            $seen[$key] = $index;
            $accepted[] = $text;
        }

        return ['accepted' => $accepted];
    }

    /**
     * @return array{section_id: int, start: int, end: int, hash: string}|null
     */
    private function source(Course $course, ItemOrigin $origin, mixed $source): ?array
    {
        if ($source === null || $source === []) {
            if ($origin->requiresSource()) {
                $this->fail('source', __('AI-drafted items must cite a source passage.'));
            }

            return null;
        }

        if (! is_array($source)) {
            $this->fail('source', __('Choose a source passage.'));

            return null;
        }

        $sectionId = $this->integer($source['section_id'] ?? null);
        $start = $this->integer($source['start'] ?? null);
        $end = $this->integer($source['end'] ?? null);

        $section = $sectionId === null ? null : SourceSection::query()->find($sectionId);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

        // Sections of other courses look the same as missing ones.
        if ($section === null || $version === null || $version->course_id !== $course->id) {
            $this->fail('source.section_id', __('Choose a section of this course’s material.'));

            return null;
        }

        if ($version->status !== MaterialStatus::Ready || $version->normalized_text === null) {
            $this->fail('source.section_id', __('That material version has not been parsed successfully.'));

            return null;
        }

        if ($start === null || $end === null || $start < $section->start || $end > $section->end || $start >= $end) {
            $this->fail('source', __('The passage must lie inside the chosen section.'));

            return null;
        }

        if ($end - $start > self::MAX_SPAN) {
            $this->fail('source', __('The passage may be at most :max characters long.', ['max' => self::MAX_SPAN]));

            return null;
        }

        try {
            $section->verifiedText($version->normalized_text);
        } catch (SectionHashMismatch) {
            $this->fail('source.section_id', __('The section no longer matches its stored hash.'));

            return null;
        }

        $span = mb_substr($version->normalized_text, $start, $end - $start, 'UTF-8');
        if (trim($span) === '') {
            $this->fail('source', __('The passage is blank.'));

            return null;
        }

        return ['section_id' => $section->id, 'start' => $start, 'end' => $end, 'hash' => TextHash::of($span)];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function rejectPresent(array $input, string $field, string $message): void
    {
        $value = $input[$field] ?? null;

        if ($value !== null && $value !== [] && $value !== '') {
            $this->fail($field, $message);
        }
    }

    private function text(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $normalized = Normalizer::normalize($value, Normalizer::FORM_C);

        return trim(str_replace("\r\n", "\n", is_string($normalized) ? $normalized : $value));
    }

    private function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    private function fail(string $field, string $message): void
    {
        $this->errors[$field][] = $message;
    }
}
