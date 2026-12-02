<?php

declare(strict_types=1);

namespace App\Actions\Items;

use App\Models\Item;
use RuntimeException;

/**
 * The item changed since the editor loaded it (another tab or another
 * author saved first). Nothing was written; reload and edit again.
 */
final class ItemVersionConflict extends RuntimeException
{
    public function __construct(public readonly Item $current, public readonly int $expectedVersion)
    {
        parent::__construct("Item {$current->id} is at version {$current->version}, not {$expectedVersion}.");
    }
}
