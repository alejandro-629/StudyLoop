<?php

declare(strict_types=1);

namespace App\Actions\Explanations;

use RuntimeException;

/**
 * The learner has not answered this card yet, so no explanation is given
 * (it would show the answer before they try).
 */
final class ExplanationNotAvailable extends RuntimeException {}
