<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

/**
 * The proposals as received (still untrusted) and the model that wrote
 * them.
 */
final class DraftResponse
{
    /**
     * @param  list<mixed>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly string $model,
    ) {}
}
