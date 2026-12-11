<?php

declare(strict_types=1);

namespace App\Actions\Decks;

use RuntimeException;

/**
 * The deck cannot be published as it stands. `problems` maps item ids
 * to a reason code (`retired`, `awaiting_review`, `source_changed`,
 * `incomplete`); an empty
 * deck has no items and no problems.
 */
final class DeckNotPublishable extends RuntimeException
{
    /**
     * @param  array<int, string>  $problems
     */
    public function __construct(string $message, public readonly array $problems = [])
    {
        parent::__construct($message);
    }
}
