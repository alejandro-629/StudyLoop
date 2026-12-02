<?php

declare(strict_types=1);

namespace App\Actions\Decks;

use App\Models\DeckVersion;
use RuntimeException;

/**
 * Publishing would produce exactly the content of the latest version, so
 * no new version is created.
 */
final class DeckUnchanged extends RuntimeException
{
    public function __construct(public readonly DeckVersion $latest)
    {
        parent::__construct("Deck version {$latest->version} already has this content.");
    }
}
