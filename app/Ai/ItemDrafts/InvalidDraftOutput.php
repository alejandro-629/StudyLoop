<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use RuntimeException;

/**
 * The model's answer did not have the top-level shape we asked for, so
 * none of it is kept. Retrying the same prompt is not expected to help.
 */
final class InvalidDraftOutput extends RuntimeException {}
