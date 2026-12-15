<?php

declare(strict_types=1);

namespace App\Ai\Explanations;

use App\Ai\Agents\ItemExplanationAgent;
use App\Ai\ItemDrafts\DraftUsage;
use App\Ai\ItemDrafts\ItemDrafter;
use App\Support\Explanations\ExplanationQuestion;

/**
 * The one place that asks a model for a "Why?" explanation. `mock`
 * answers locally; `hosted` and `local` use the same SDK provider, model
 * and timeout as item drafting (`studyloop.ai.providers`). Provider
 * errors are left to the queued job, which retries them.
 */
final class ItemExplainer
{
    public function explain(string $provider, ?string $heading, string $passage, ExplanationQuestion $question): ExplanationResponse
    {
        $request = ExplanationPrompt::request($heading, $passage, $question);

        if ($provider === 'mock') {
            $answer = MockExplainer::explain($passage, $question);
            $usage = DraftUsage::estimate(ExplanationPrompt::current()->instructions."\n".$request, (string) json_encode($answer));

            return new ExplanationResponse($answer, MockExplainer::MODEL, $usage);
        }

        $settings = ItemDrafter::settings($provider);

        $response = ItemExplanationAgent::make()->prompt(
            $request,
            provider: $settings['sdk_provider'],
            model: $settings['model'],
            timeout: $settings['timeout_seconds'],
        );

        return new ExplanationResponse(
            $response->toArray(),
            $response->meta->model ?? $settings['model'] ?? 'unknown',
            new DraftUsage($response->usage->inputTokens, $response->usage->outputTokens),
        );
    }
}
