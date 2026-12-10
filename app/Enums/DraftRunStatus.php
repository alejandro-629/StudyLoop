<?php

declare(strict_types=1);

namespace App\Enums;

enum DraftRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';

    public function isActive(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }

    public function label(): string
    {
        return match ($this) {
            self::Queued => __('Queued'),
            self::Running => __('Drafting'),
            self::Completed => __('Done'),
            self::Failed => __('Failed'),
        };
    }
}
