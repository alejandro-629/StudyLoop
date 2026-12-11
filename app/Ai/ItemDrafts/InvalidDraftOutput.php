<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use RuntimeException;

/**
 * The model's answer did not have the top-level shape we asked for, so
 * none of it is kept. Retrying the same prompt is not expected to help.
 * The call still used tokens, so the model and usage travel with it.
 */
final class InvalidDraftOutput extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $model = null,
        public readonly DraftUsage $usage = new DraftUsage,
    ) {
        parent::__construct($message);
    }
}
