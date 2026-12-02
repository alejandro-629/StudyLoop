<?php

declare(strict_types=1);

namespace App\Actions\Decks;

use App\Models\Deck;
use App\Models\Item;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces a deck's working item list (in the given order). Items must
 * belong to the deck's course and must not be retired. Learners are not
 * affected until the deck is published.
 */
final class SetDeckItems
{
    public const MAX_ITEMS = 200;

    /**
     * @param  list<int>  $itemIds
     *
     * @throws ValidationException
     */
    public function handle(Deck $deck, array $itemIds): void
    {
        if (count($itemIds) !== count(array_unique($itemIds))) {
            throw ValidationException::withMessages(['items' => __('An item can be in a deck only once.')]);
        }

        if (count($itemIds) > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => __('A deck may hold at most :max items.', ['max' => self::MAX_ITEMS])]);
        }

        DB::transaction(function () use ($deck, $itemIds): void {
            Deck::query()->whereKey($deck->id)->lockForUpdate()->first();

            $usable = Item::query()
                ->whereIn('id', $itemIds)
                ->where('course_id', $deck->course_id)
                ->get()
                ->reject(fn (Item $item): bool => $item->isRetired())
                ->modelKeys();

            $unusable = array_values(array_diff($itemIds, $usable));
            if ($unusable !== []) {
                // Items of other courses are reported like missing ones.
                throw ValidationException::withMessages(['items' => __('These items cannot be added: :ids.', ['ids' => implode(', ', $unusable)])]);
            }

            DB::table('deck_items')->where('deck_id', $deck->id)->delete();
            DB::table('deck_items')->insert(array_map(
                fn (int $id, int $index): array => ['deck_id' => $deck->id, 'item_id' => $id, 'position' => $index + 1],
                $itemIds,
                array_keys($itemIds),
            ));
        });
    }
}
