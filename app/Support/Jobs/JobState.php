<?php

declare(strict_types=1);

namespace App\Support\Jobs;

/**
 * The four states the job status page shows, whatever the underlying
 * record calls them (a material version is `pending` while it waits and
 * while it is parsed; a draft run is `queued`, then `running`).
 */
enum JobState: string
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    public function isActive(): bool
    {
        return $this === self::Waiting || $this === self::Running;
    }

    public function label(): string
    {
        return match ($this) {
            self::Waiting => __('Waiting'),
            self::Running => __('Running'),
            self::Done => __('Done'),
            self::Failed => __('Failed'),
        };
    }
}
