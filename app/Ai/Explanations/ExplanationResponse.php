<?php

declare(strict_types=1);

namespace App\Ai\Explanations;

use App\Ai\ItemDrafts\DraftUsage;

/**
 * The model's answer as received (still untrusted), the model that wrote
 * it and the tokens the call used.
 */
final class ExplanationResponse
{
    public function __construct(
        public readonly mixed $answer,
        public readonly string $model,
        public readonly DraftUsage $usage = new DraftUsage,
    ) {}
}
