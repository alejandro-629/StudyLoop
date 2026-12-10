<?php

declare(strict_types=1);

namespace App\Actions\Decks;

use App\Enums\ItemStatus;
use App\Models\Deck;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\User;
use App\Support\Items\SourceSpan;
use Illuminate\Support\Facades\DB;

/**
 * Publishes a deck: snapshots every item's current content into a new,
 * immutable deck version and marks those items published. Refuses empty
 * decks, retired items, items whose cited passage no longer matches its
 * hash, and content identical to the latest version. Callers authorize
 * (`CohortPolicy::manageDecks`) first.
 */
final class PublishDeck
{
    /**
     * @throws DeckNotPublishable
     * @throws DeckUnchanged
     */
    public function handle(User $publisher, Deck $deck): DeckVersion
    {
        return DB::transaction(function () use ($publisher, $deck): DeckVersion {
            // Serializes publishing (and item list edits) per deck.
            Deck::query()->whereKey($deck->id)->lockForUpdate()->first();

            $items = $deck->items()->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DeckNotPublishable('An empty deck cannot be published.');
            }

            $problems = [];
            foreach ($items as $item) {
                $problem = $this->problem($item);
                if ($problem !== null) {
                    $problems[$item->id] = $problem;
                }
            }

            if ($problems !== []) {
                throw new DeckNotPublishable('Some items cannot be published.', $problems);
            }

            $snapshot = $items->map(fn (Item $item): array => [
                'item_id' => $item->id,
                'item_version' => $item->version,
                'type' => $item->type->value,
                'prompt' => $item->prompt,
                'choices' => $item->choices,
                'answer' => $item->answer,
                'source' => $item->hasSource() ? [
                    'section_id' => (int) $item->source_section_id,
                    'start' => (int) $item->span_start,
                    'end' => (int) $item->span_end,
                    'hash' => (string) $item->span_hash,
                ] : null,
            ])->values()->all();

            $hash = hash('sha256', (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $latest = DeckVersion::query()->where('deck_id', $deck->id)->orderByDesc('version')->first();
            if ($latest !== null && hash_equals($latest->content_sha256, $hash)) {
                throw new DeckUnchanged($latest);
            }

            $version = DeckVersion::query()->create([
                'deck_id' => $deck->id,
                'version' => ($latest->version ?? 0) + 1,
                'items' => $snapshot,
                'item_count' => count($snapshot),
                'content_sha256' => $hash,
                'published_by' => $publisher->id,
                'published_at' => now(),
            ]);

            Item::query()->whereIn('id', $items->modelKeys())->update(['status' => ItemStatus::Published->value]);

            return $version;
        });
    }

    private function problem(Item $item): ?string
    {
        if ($item->isRetired()) {
            return 'retired';
        }

        // AI items held for review only reach learners after an
        // instructor accepts them in the review workbench.
        if ($item->status === ItemStatus::InReview) {
            return 'awaiting_review';
        }

        if ($item->answer === []) {
            return 'incomplete';
        }

        return SourceSpan::isIntact($item) ? null : 'source_changed';
    }
}
