<?php

declare(strict_types=1);

namespace App\Support\Jobs;

use Carbon\CarbonInterface;

/**
 * One background job as the status page shows it. Holds names, states,
 * reason labels and times only — never material text or draft content.
 */
final readonly class JobStatusRow
{
    public function __construct(
        public string $kind,
        public string $subject,
        public JobState $state,
        public string $stateLabel,
        public ?string $failure,
        public ?string $outcome,
        public int $attempts,
        public ?CarbonInterface $queuedAt,
        public ?CarbonInterface $finishedAt,
        public bool $stale,
        public ?string $url,
    ) {}
}
