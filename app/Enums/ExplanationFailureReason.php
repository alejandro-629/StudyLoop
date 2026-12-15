<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why an explanation is not available. Only outages and an exhausted
 * budget are worth asking again for; the other reasons give the same
 * result until the item or the material changes.
 */
enum ExplanationFailureReason: string
{
    // The item cites no source passage, so there is nothing to quote.
    case NoSource = 'no_source';
    // The cited passage no longer matches its stored hash.
    case SourceChanged = 'source_changed';
    case BudgetExhausted = 'budget_exhausted';
    case ModelUnavailable = 'model_unavailable';
    // The answer broke one of the explanation rules (see ExplanationProblem).
    case InvalidOutput = 'invalid_output';

    public function isRetryable(): bool
    {
        return $this === self::ModelUnavailable || $this === self::BudgetExhausted;
    }
}
