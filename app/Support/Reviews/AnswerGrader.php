<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Enums\ItemType;
use App\Enums\RecallRating;
use App\Support\Items\AnswerNormalizer;
use App\Support\Items\ClozeText;
use StudyLoop\Scheduler\Grade;

/**
 * Grades a response against an item snapshot from a published deck
 * version, so the learner is graded on exactly what they were shown.
 *
 * - Multiple choice: `{"choice": <index>}`; correct when it is the key.
 * - Cloze: `{"blanks": [..]}`, one entry per gap; correct when every gap
 *   matches one of its alternatives.
 * - Short answer: `{"text": ".."}`; correct when it matches an accepted answer.
 *
 * Text is compared with {@see AnswerNormalizer}. A correct answer gets
 * the learner's recall rating (default "good" → 4); a wrong one gets 1,
 * or 0 when nothing at all was answered.
 *
 * Grading is deterministic: it reads only the snapshot and the response
 * (no clock, locale or database), so the same pair always gets the same
 * result. `tests/fixtures/grading-golden.json` pins that behaviour.
 */
final class AnswerGrader
{
    public const MAX_TEXT = 200;

    /** Stored on every review log as `grading_rules`. */
    public const RULES_VERSION = AnswerNormalizer::RULES_VERSION;

    /**
     * @param  array{type: string, choices: list<string>|null, answer: array<string, mixed>, prompt: string}  $item
     * @param  array<string, mixed>  $response
     *
     * @throws InvalidReviewResponse
     */
    public function grade(array $item, array $response, ?RecallRating $rating = null): GradedAnswer
    {
        [$correct, $blank, $canonical, $expected] = match (ItemType::from($item['type'])) {
            ItemType::MultipleChoice => $this->multipleChoice($item, $response),
            ItemType::Cloze => $this->cloze($item, $response),
            ItemType::ShortAnswer => $this->shortAnswer($item, $response),
        };

        $grade = match (true) {
            $correct => ($rating ?? RecallRating::Good)->grade(),
            $blank => Grade::Blackout,
            default => Grade::Incorrect,
        };

        return new GradedAnswer($correct, $grade, $canonical, $expected);
    }

    /**
     * @param  array{type: string, choices: list<string>|null, answer: array<string, mixed>, prompt: string}  $item
     * @param  array<string, mixed>  $response
     * @return array{0: bool, 1: bool, 2: array<string, mixed>, 3: list<string>}
     */
    private function multipleChoice(array $item, array $response): array
    {
        $choices = $item['choices'] ?? [];
        $choice = $response['choice'] ?? null;
        if (is_string($choice) && preg_match('/^\d+$/', $choice) === 1) {
            $choice = (int) $choice;
        }

        if (! is_int($choice) || $choice < 0 || $choice >= count($choices)) {
            throw new InvalidReviewResponse('Pick one of the choices.');
        }

        $key = $item['answer']['correct_index'] ?? null;

        return [$choice === $key, false, ['choice' => $choice], [is_int($key) ? (string) ($choices[$key] ?? '') : '']];
    }

    /**
     * @param  array{type: string, choices: list<string>|null, answer: array<string, mixed>, prompt: string}  $item
     * @param  array<string, mixed>  $response
     * @return array{0: bool, 1: bool, 2: array<string, mixed>, 3: list<string>}
     */
    private function cloze(array $item, array $response): array
    {
        /** @var list<list<string>> $blanks */
        $blanks = $item['answer']['blanks'] ?? array_map(ClozeText::alternatives(...), ClozeText::gaps($item['prompt']));
        $given = $response['blanks'] ?? null;

        if (! is_array($given) || ! array_is_list($given) || count($given) !== count($blanks)) {
            throw new InvalidReviewResponse(sprintf('Fill in all %d gaps.', count($blanks)));
        }

        $texts = array_map($this->text(...), $given);
        $correct = true;
        foreach ($blanks as $index => $alternatives) {
            $correct = $correct && $this->matchesAny($texts[$index], $alternatives);
        }

        return [
            $correct,
            implode('', $texts) === '',
            ['blanks' => $texts],
            array_map(fn (array $alternatives): string => (string) ($alternatives[0] ?? ''), $blanks),
        ];
    }

    /**
     * @param  array{type: string, choices: list<string>|null, answer: array<string, mixed>, prompt: string}  $item
     * @param  array<string, mixed>  $response
     * @return array{0: bool, 1: bool, 2: array<string, mixed>, 3: list<string>}
     */
    private function shortAnswer(array $item, array $response): array
    {
        /** @var list<string> $accepted */
        $accepted = $item['answer']['accepted'] ?? [];
        $text = $this->text($response['text'] ?? '');

        return [$this->matchesAny($text, $accepted), $text === '', ['text' => $text], [(string) ($accepted[0] ?? '')]];
    }

    /**
     * @param  list<string>  $alternatives
     */
    private function matchesAny(string $text, array $alternatives): bool
    {
        $given = AnswerNormalizer::normalize($text);
        if ($given === '') {
            return false;
        }

        foreach ($alternatives as $alternative) {
            if ($given === AnswerNormalizer::normalize($alternative)) {
                return true;
            }
        }

        return false;
    }

    private function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (! is_string($value)) {
            throw new InvalidReviewResponse('Answers must be text.');
        }

        $text = trim($value);
        if (mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            throw new InvalidReviewResponse(sprintf('An answer may have at most %d characters.', self::MAX_TEXT));
        }

        return $text;
    }
}
