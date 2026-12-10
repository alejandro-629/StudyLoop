<?php

declare(strict_types=1);

namespace App\Support\Drafts;

use App\Enums\DraftProblem;
use App\Enums\ItemType;

/**
 * The outcome of checking one proposal: either no problems and a span, or
 * the rules it broke (with a short message each).
 */
final class CheckedDraft
{
    /**
     * @param  array{start: int, end: int, hash: string}|null  $span  absolute code-point offsets
     * @param  list<array{rule: string, message: string}>  $problems
     */
    public function __construct(
        public readonly ?ItemType $type,
        public readonly ?array $span,
        public readonly array $problems,
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    public function has(DraftProblem $problem): bool
    {
        return in_array($problem->value, array_column($this->problems, 'rule'), true);
    }
}
