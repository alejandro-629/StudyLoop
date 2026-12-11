<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\AiDraftRun;
use App\Support\Drafts\DraftChannel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A drafting run was queued, started, completed or failed. Reviewers with
 * the workbench open reload their list when it arrives.
 */
final class DraftRunUpdated implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $runId,
        public readonly int $courseId,
        public readonly string $status,
        public readonly ?string $failureReason,
        public readonly int $validCount,
        public readonly int $invalidCount,
    ) {}

    public static function fromRun(AiDraftRun $run): self
    {
        return new self(
            $run->id,
            $run->course_id,
            $run->status->value,
            $run->failure_reason?->value,
            (int) $run->valid_count,
            (int) $run->invalid_count,
        );
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel(DraftChannel::name($this->courseId));
    }

    public function broadcastAs(): string
    {
        return 'draft.run-updated';
    }

    /**
     * @return array{runId: int, status: string, failureReason: string|null, validCount: int, invalidCount: int}
     */
    public function broadcastWith(): array
    {
        return [
            'runId' => $this->runId,
            'status' => $this->status,
            'failureReason' => $this->failureReason,
            'validCount' => $this->validCount,
            'invalidCount' => $this->invalidCount,
        ];
    }
}
