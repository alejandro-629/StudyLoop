<?php

declare(strict_types=1);

namespace App\Ai\Explanations;

use App\Ai\ItemDrafts\DraftPrompt;
use App\Support\Explanations\ExplanationQuestion;

/**
 * The versioned instructions for "Why?" explanations
 * (`resources/prompts/<version>.md`) and the user message built for one
 * item: the question as learners saw it, its correct answer and the
 * item's linked passage. Learner answers and account data are never sent.
 */
final class ExplanationPrompt
{
    public static function current(): DraftPrompt
    {
        return DraftPrompt::load((string) config('studyloop.ai.explanation_prompt'));
    }

    public static function request(?string $heading, string $passage, ExplanationQuestion $question): string
    {
        $lines = ['Question: '.$question->text];

        foreach ($question->choices as $index => $choice) {
            $lines[] = sprintf('Choice %d: %s', $index + 1, $choice);
        }

        $lines[] = 'Correct answer: '.$question->answerText();
        $lines[] = 'Section heading: '.($heading ?? '(none)');
        $lines[] = 'Passage (between the markers):';
        $lines[] = '<<<PASSAGE';
        $lines[] = $passage;
        $lines[] = 'PASSAGE>>>';

        return implode("\n", $lines);
    }
}
