<?php

declare(strict_types=1);

namespace StudyLoop\Scheduler;

/**
 * One answered review as the scheduler sees it: the grade and the learner's
 * study day. Everything else in a review log (response, timing) is ignored.
 */
final readonly class Review
{
    public function __construct(
        public Grade $grade,
        public StudyDay $reviewedOn,
    ) {}
}
