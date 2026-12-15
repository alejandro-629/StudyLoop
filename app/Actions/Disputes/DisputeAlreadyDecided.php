<?php

declare(strict_types=1);

namespace App\Actions\Disputes;

use RuntimeException;

/**
 * Someone else decided the dispute first; decisions are final.
 */
final class DisputeAlreadyDecided extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('This dispute was already decided.'));
    }
}
