<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Cohort;
use App\Support\Analytics\ItemStatisticsRollup;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Nightly item statistics for one cohort, on the analytics queue. The
 * cut-off is fixed when the job is dispatched, so a retry computes
 * exactly what the first attempt would have. One job per cohort waits
 * in the queue at a time.
 */
final class RollupCohortAnalytics implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Below the analytics supervisor's 270 s (tests/Feature/Ops/QueueTopologyTest.php). */
    public int $timeout = 240;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $cohortId,
        public readonly string $through,
    ) {
        $this->onQueue((string) config('studyloop.queues.analytics'));
    }

    public function uniqueId(): string
    {
        return (string) $this->cohortId;
    }

    public function handle(ItemStatisticsRollup $rollup): void
    {
        $cohort = Cohort::query()->find($this->cohortId);
        if ($cohort === null) {
            return;
        }

        $written = $rollup->run($cohort, Carbon::parse($this->through));

        Log::info('analytics.rollup.finished', [
            'cohort_id' => $cohort->id,
            'item_versions' => $written,
            'through' => $this->through,
        ]);
    }
}
