<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use App\Ai\Agents\ItemDraftAgent;
use App\Enums\ItemType;

/**
 * The one place that talks to a drafting model. `mock` drafts locally and
 * deterministically; `hosted` goes through the Laravel AI SDK agent.
 * Errors from the provider are left to the caller (the queued job retries
 * them); an answer without an `items` list is {@see InvalidDraftOutput}.
 */
final class ItemDrafter
{
    public const PROVIDERS = ['mock', 'hosted'];

    /**
     * @param  list<ItemType>  $types
     *
     * @throws InvalidDraftOutput
     */
    public function draft(string $provider, ?string $heading, string $sectionText, array $types, int $count): DraftResponse
    {
        if ($provider === 'mock') {
            return new DraftResponse(MockDraftWriter::write($sectionText, $types, $count), MockDraftWriter::MODEL);
        }

        $model = config('studyloop.ai.hosted_model');

        // A structured agent: the SDK parses the JSON answer into an array.
        $response = ItemDraftAgent::make()->prompt(
            DraftPrompt::request($heading, $sectionText, $types, $count),
            provider: (string) config('studyloop.ai.hosted_provider'),
            model: is_string($model) && $model !== '' ? $model : null,
            timeout: (int) config('studyloop.ai.timeout_seconds'),
        );

        $structured = $response->toArray();

        if (! isset($structured['items']) || ! is_array($structured['items']) || ! array_is_list($structured['items'])) {
            throw new InvalidDraftOutput('The answer has no list of items.');
        }

        return new DraftResponse($structured['items'], $response->meta->model ?? 'unknown');
    }
}
