<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\Explanations\ExplanationPrompt;
use App\Support\Explanations\ExplanationValidator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Explains why an item's correct answer is right from the item's linked
 * passage. The answer is untrusted input, checked by
 * {@see ExplanationValidator} before any learner sees it.
 */
final class ItemExplanationAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): string
    {
        return ExplanationPrompt::current()->instructions;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'covered' => $schema->boolean()->required(),
            'explanation' => $schema->string()->required(),
            'quote' => $schema->string()->required(),
        ];
    }
}
