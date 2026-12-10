<?php

declare(strict_types=1);

namespace App\Actions\Drafts;

use RuntimeException;

/**
 * The passage the draft cites no longer reads the text it was drafted
 * from, so it cannot be accepted.
 */
final class DraftSourceChanged extends RuntimeException {}
