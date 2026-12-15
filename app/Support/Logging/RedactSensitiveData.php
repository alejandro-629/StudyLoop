<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * Log channel tap: adds {@see LogRedactor} to the channel's processors.
 * Monolog runs processors last-pushed first, and Laravel pushes the
 * request context processor after the taps, so the redactor also sees
 * the request ID and any other shared context.
 */
final class RedactSensitiveData
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new LogRedactor);
        }
    }
}
