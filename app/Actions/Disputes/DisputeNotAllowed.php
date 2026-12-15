<?php

declare(strict_types=1);

namespace App\Actions\Disputes;

use RuntimeException;

/**
 * A learner may not dispute this card (yet, or again).
 */
final class DisputeNotAllowed extends RuntimeException {}
