<?php

declare(strict_types=1);

namespace App\Actions\Reviews;

use RuntimeException;

/**
 * The deck version does not belong to the cohort or does not contain the
 * item. Looks the same whether the version exists elsewhere or not at all.
 */
final class ItemNotReviewable extends RuntimeException {}
