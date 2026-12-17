<?php

declare(strict_types=1);

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;

/**
 * Per-user limits on Livewire actions that cost money or reviewer time:
 * asking for AI drafts, asking for an explanation and opening a dispute.
 * They sit on top of the coarse limit on every Livewire request
 * (`throttle:livewire`) and of the organization's AI token budget.
 */
final class ActionThrottle
{
    /** Limit names → [config key under studyloop.security.rate_limits, window in seconds]. */
    public const ACTIONS = [
        'drafts' => ['draft_requests_per_minute', 60],
        'explanations' => ['explanations_per_minute', 60],
        'disputes' => ['disputes_per_hour', 3600],
    ];

    /**
     * Counts one attempt. Returns null when it is allowed, otherwise the
     * number of seconds until the next attempt will be.
     */
    public function attempt(string $action, User $user): ?int
    {
        if (! isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException("Unknown throttled action [{$action}].");
        }

        [$key, $window] = self::ACTIONS[$action];
        $limit = (int) config("studyloop.security.rate_limits.{$key}");

        if ($limit <= 0) {
            return null;
        }

        $bucket = "action:{$action}:user:{$user->id}";

        if (RateLimiter::tooManyAttempts($bucket, $limit)) {
            return max(1, RateLimiter::availableIn($bucket));
        }

        RateLimiter::hit($bucket, $window);

        return null;
    }
}
