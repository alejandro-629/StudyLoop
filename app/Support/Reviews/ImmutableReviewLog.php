<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use App\Models\ReviewLog;
use LogicException;

final class ImmutableReviewLog extends LogicException
{
    public static function forLog(ReviewLog $log): self
    {
        return new self(sprintf('Review log %d is append-only and cannot be changed or deleted.', $log->id));
    }
}
