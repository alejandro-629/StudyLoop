<?php

declare(strict_types=1);

namespace App\Ai\Explanations;

use App\Support\Explanations\ExplanationQuestion;
use App\Support\Items\AnswerNormalizer;

/**
 * Deterministic stand-in for an explanation model (`AI_PROVIDER=mock`).
 * It quotes the first sentence of the passage that contains the correct
 * answer and says it is not covered when no sentence does.
 */
final class MockExplainer
{
    public const MODEL = 'studyloop-mock-explain-1';

    /**
     * @return array{covered: bool, explanation: string, quote: string}
     */
    public static function explain(string $passage, ExplanationQuestion $question): array
    {
        $sentences = preg_split('/(?<=[.!?])\s+|\n+/u', trim($passage), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($question->alternatives() as $answer) {
            $wanted = AnswerNormalizer::normalize($answer);
            if ($wanted === '') {
                continue;
            }

            foreach ($sentences as $sentence) {
                if (str_contains(AnswerNormalizer::normalize($sentence), $wanted)) {
                    return [
                        'covered' => true,
                        'explanation' => __('The correct answer is “:answer”. Your course material states it in the quoted sentence.', ['answer' => $answer]),
                        'quote' => trim($sentence),
                    ];
                }
            }
        }

        return ['covered' => false, 'explanation' => '', 'quote' => ''];
    }
}
