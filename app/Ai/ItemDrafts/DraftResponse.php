<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

/**
 * The proposals as received (still untrusted), the model that wrote them
 * and the tokens the call used.
 */
final class DraftResponse
{
    /**
     * @param  list<mixed>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly string $model,
        public readonly DraftUsage $usage = new DraftUsage,
    ) {}
}
