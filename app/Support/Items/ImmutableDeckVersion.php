<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\DeckVersion;
use LogicException;

final class ImmutableDeckVersion extends LogicException
{
    public static function forVersion(DeckVersion $version): self
    {
        return new self("Deck version {$version->version} of deck {$version->deck_id} is published and cannot change.");
    }
}
