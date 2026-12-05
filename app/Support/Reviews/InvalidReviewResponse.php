<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use InvalidArgumentException;

/**
 * The submitted response does not fit the item type (no choice picked, a
 * choice that does not exist, the wrong number of cloze gaps, text that
 * is too long). Nothing is stored.
 */
final class InvalidReviewResponse extends InvalidArgumentException {}
