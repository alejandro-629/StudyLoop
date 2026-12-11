<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use App\Enums\ItemType;
use App\Support\Items\AnswerNormalizer;

/**
 * Deterministic stand-in for a drafting model, used when
 * `AI_PROVIDER=mock` (demos, local development, CI). It gaps the longest
 * word of each sentence, so its drafts are grounded but plain; the same
 * section always gives the same drafts.
 */
final class MockDraftWriter
{
    public const MODEL = 'studyloop-mock-1';

    /**
     * @param  list<ItemType>  $types
     * @return list<array<string, mixed>>
     */
    public static function write(string $sectionText, array $types, int $count): array
    {
        if ($types === [] || $count < 1) {
            return [];
        }

        $sentences = self::sentences($sectionText);
        $keywords = array_column($sentences, 'word');
        $items = [];

        foreach ($sentences as $index => $sentence) {
            if (count($items) >= $count) {
                break;
            }

            $type = $types[$index % count($types)];
            $blanked = self::replaceFirst($sentence['text'], $sentence['word'], '_____');
            $item = [
                'type' => $type->value,
                'prompt' => __('Which word completes this statement from the material? :statement', ['statement' => $blanked]),
                'choices' => [],
                'correct_choice' => null,
                'accepted_answers' => [],
                'quote' => $sentence['text'],
                'quote_start' => $sentence['start'],
            ];

            if ($type === ItemType::Cloze) {
                $item['prompt'] = self::replaceFirst($sentence['text'], $sentence['word'], '{{'.$sentence['word'].'}}');
            } elseif ($type === ItemType::ShortAnswer) {
                $item['accepted_answers'] = [$sentence['word']];
            } else {
                $choices = self::choices($sentence['word'], $keywords);
                if (count($choices) < 2) {
                    continue;
                }
                $correct = $index % count($choices);
                [$choices[0], $choices[$correct]] = [$choices[$correct], $choices[0]];
                $item['choices'] = $choices;
                $item['correct_choice'] = $correct;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Sentences of at least four words, with their code-point offset and
     * longest word of five or more letters.
     *
     * @return list<array{text: string, start: int, word: string}>
     */
    private static function sentences(string $text): array
    {
        preg_match_all('/[^\s.!?#][^.!?\n]*[.!?]/u', $text, $matches, PREG_OFFSET_CAPTURE);

        $sentences = [];
        foreach ($matches[0] as [$sentence, $byteOffset]) {
            if (str_contains($sentence, '{') || str_contains($sentence, '}') || preg_match_all('/\S+/u', $sentence) < 4) {
                continue;
            }

            preg_match_all('/\p{L}[\p{L}\p{M}]{4,}/u', $sentence, $words);
            $word = '';
            foreach ($words[0] as $candidate) {
                if (mb_strlen($candidate, 'UTF-8') > mb_strlen($word, 'UTF-8')) {
                    $word = $candidate;
                }
            }

            if ($word !== '') {
                $sentences[] = ['text' => $sentence, 'start' => mb_strlen(substr($text, 0, $byteOffset), 'UTF-8'), 'word' => $word];
            }
        }

        return $sentences;
    }

    /**
     * The answer plus up to two other keywords of the section as
     * distractors.
     *
     * @param  list<string>  $keywords
     * @return list<string>
     */
    private static function choices(string $answer, array $keywords): array
    {
        $choices = [$answer];
        $seen = [AnswerNormalizer::normalize($answer) => true];

        foreach ($keywords as $keyword) {
            $key = AnswerNormalizer::normalize($keyword);
            if (count($choices) >= 3 || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $choices[] = $keyword;
        }

        return $choices;
    }

    private static function replaceFirst(string $haystack, string $needle, string $replacement): string
    {
        $position = strpos($haystack, $needle);

        return $position === false ? $haystack : substr_replace($haystack, $replacement, $position, strlen($needle));
    }
}
