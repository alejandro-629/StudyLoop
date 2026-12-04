<?php

declare(strict_types=1);

namespace App\Support\Reviews;

use StudyLoop\Scheduler\Grade;

final readonly class GradedAnswer
{
    /**
     * @param  array<string, mixed>  $response  the response in canonical form, as stored in the log
     * @param  list<string>  $expected  the answer to show as feedback (one entry per cloze gap)
     */
    public function __construct(
        public bool $correct,
        public Grade $grade,
        public array $response,
        public array $expected,
    ) {}
}
