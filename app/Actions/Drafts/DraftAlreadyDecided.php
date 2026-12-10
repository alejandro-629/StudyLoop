<?php

declare(strict_types=1);

namespace App\Actions\Drafts;

use RuntimeException;

/**
 * The draft is no longer waiting for review (another reviewer decided it,
 * or validation refused it).
 */
final class DraftAlreadyDecided extends RuntimeException {}
