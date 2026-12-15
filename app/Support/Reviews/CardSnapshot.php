<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Actions\Reviews\ItemNotReviewable;
use App\Models\Cohort;
use App\Models\Deck;
use App\Models\DeckVersion;

/**
 * The item content a learner was shown: its snapshot in a published
 * version of one of the cohort's decks, answer key included (server side
 * only, for grading).
 */
final class CardSnapshot
{
    /**
     * @return array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null, answer: array<string, mixed>, source?: array{section_id: int, start: int, end: int, hash: string}|null}
     *
     * @throws ItemNotReviewable
     */
    public static function find(Cohort $cohort, int $deckVersionId, int $itemId): array
    {
        $version = DeckVersion::query()
            ->whereKey($deckVersionId)
            ->whereIn('deck_id', Deck::query()->select('id')->where('cohort_id', $cohort->id))
            ->first();

        foreach ($version->items ?? [] as $item) {
            if ($item['item_id'] === $itemId) {
                return $item;
            }
        }

        throw new ItemNotReviewable('This card is not part of a deck of this cohort.');
    }
}
