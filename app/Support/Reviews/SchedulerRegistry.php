<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use InvalidArgumentException;
use StudyLoop\Scheduler\Fsrs;
use StudyLoop\Scheduler\Scheduler;
use StudyLoop\Scheduler\Sm2;

/**
 * The scheduling algorithms StudyLoop can run. The feature flag
 * `studyloop.scheduler.algorithm` (STUDYLOOP_SCHEDULER) picks the one for
 * cards a learner reviews for the first time; a card keeps the algorithm it
 * started with (review_states.algorithm), so turning the flag on or off never
 * reinterprets a stored state.
 */
final class SchedulerRegistry
{
    public const ALGORITHMS = [Sm2::ALGORITHM, Fsrs::ALGORITHM];

    public function __construct(private readonly string $defaultAlgorithm) {}

    public function default(): Scheduler
    {
        return $this->for($this->defaultAlgorithm);
    }

    public function for(string $algorithm): Scheduler
    {
        return match ($algorithm) {
            Sm2::ALGORITHM => new Sm2,
            Fsrs::ALGORITHM => new Fsrs,
            default => throw new InvalidArgumentException(sprintf(
                'Unknown scheduling algorithm "%s"; expected one of: %s.',
                $algorithm,
                implode(', ', self::ALGORITHMS),
            )),
        };
    }
}
