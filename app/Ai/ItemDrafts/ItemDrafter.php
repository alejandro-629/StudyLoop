<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use App\Ai\Agents\ItemDraftAgent;
use App\Enums\ItemType;
use RuntimeException;

/**
 * The one place that talks to a drafting model. `mock` drafts locally and
 * deterministically; `hosted` and `local` go through the Laravel AI SDK
 * agent with the SDK provider, model and timeout configured for them in
 * `studyloop.ai.providers`. Errors from the provider are left to the
 * caller (the queued job retries them); an answer without an `items` list
 * is {@see InvalidDraftOutput}.
 */
final class ItemDrafter
{
    public const PROVIDERS = ['mock', 'hosted', 'local'];

    /**
     * @param  list<ItemType>  $types
     *
     * @throws InvalidDraftOutput
     */
    public function draft(string $provider, ?string $heading, string $sectionText, array $types, int $count): DraftResponse
    {
        $request = DraftPrompt::request($heading, $sectionText, $types, $count);

        if ($provider === 'mock') {
            $items = MockDraftWriter::write($sectionText, $types, $count);
            $usage = DraftUsage::estimate(DraftPrompt::current()->instructions."\n".$request, (string) json_encode(['items' => $items]));

            return new DraftResponse($items, MockDraftWriter::MODEL, $usage);
        }

        $settings = self::settings($provider);

        // A structured agent: the SDK parses the JSON answer into an array.
        $response = ItemDraftAgent::make()->prompt(
            $request,
            provider: $settings['sdk_provider'],
            model: $settings['model'],
            timeout: $settings['timeout_seconds'],
        );

        $model = $response->meta->model ?? $settings['model'] ?? 'unknown';
        $usage = new DraftUsage($response->usage->inputTokens, $response->usage->outputTokens);
        $structured = $response->toArray();

        if (! isset($structured['items']) || ! is_array($structured['items']) || ! array_is_list($structured['items'])) {
            throw new InvalidDraftOutput('The answer has no list of items.', $model, $usage);
        }

        return new DraftResponse($structured['items'], $model, $usage);
    }

    /**
     * The SDK provider, model (null = the provider's default) and timeout
     * for `hosted` or `local`.
     *
     * @return array{sdk_provider: string, model: string|null, timeout_seconds: int}
     */
    public static function settings(string $provider): array
    {
        $settings = config("studyloop.ai.providers.{$provider}");

        if ($provider === 'mock' || ! is_array($settings)) {
            throw new RuntimeException("No SDK settings for AI provider [{$provider}].");
        }

        $sdkProvider = $settings['sdk_provider'] ?? null;
        $model = $settings['model'] ?? null;
        $timeout = (int) ($settings['timeout_seconds'] ?? 60);

        if (! is_string($sdkProvider) || $sdkProvider === '') {
            throw new RuntimeException("AI provider [{$provider}] names no SDK provider.");
        }

        return [
            'sdk_provider' => $sdkProvider,
            'model' => is_string($model) && $model !== '' ? $model : null,
            'timeout_seconds' => max(1, $timeout),
        ];
    }
}
