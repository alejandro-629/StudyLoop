<?php

declare(strict_types=1);

namespace App\Actions\Reviews;

use RuntimeException;

/**
 * The idempotency key was already used for a different answer (another
 * card, response or rating). Nothing is stored.
 */
final class IdempotencyKeyReused extends RuntimeException {}
