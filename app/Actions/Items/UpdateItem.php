<?php

declare(strict_types=1);

namespace App\Actions\Items;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\User;
use App\Support\Items\ItemContentValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edits an item's content. The editor sends the version it loaded; a
 * stale version is refused with {@see ItemVersionConflict}. A real change
 * bumps the version, and a published item goes back to draft: published
 * deck versions keep their snapshot of the old content until the deck is
 * published again. Saving identical content changes nothing. The type is
 * fixed; retired items cannot be edited.
 */
final class UpdateItem
{
    public function __construct(private readonly ItemContentValidator $validator) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws ItemVersionConflict
     */
    public function handle(User $editor, Item $item, int $expectedVersion, array $input): Item
    {
        return DB::transaction(function () use ($editor, $item, $expectedVersion, $input): Item {
            $current = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($current->version !== $expectedVersion) {
                throw new ItemVersionConflict($current, $expectedVersion);
            }

            if ($current->isRetired()) {
                throw ValidationException::withMessages(['item' => __('Retired items cannot be edited.')]);
            }

            $course = $current->course()->firstOrFail();
            $content = $this->validator->validate($course, $current->type, $current->origin, $input);
            unset($content['type']);

            $current->fill($content);
            if (! $current->isDirty()) {
                return $current;
            }

            $current->version = $current->version + 1;
            $current->updated_by = $editor->id;
            if ($current->status === ItemStatus::Published) {
                $current->status = ItemStatus::Draft;
            }
            $current->save();

            return $current;
        });
    }
}
