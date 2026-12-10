<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How one model call ended, as recorded in `ai_usage_records`.
 */
enum AiCallOutcome: string
{
    // The model answered with a list of items (each still validated).
    case Answered = 'answered';
    // The model answered, but not in the shape asked for.
    case InvalidOutput = 'invalid_output';
    // The call failed (timeout, network, provider error); the job retries.
    case Error = 'error';
}
