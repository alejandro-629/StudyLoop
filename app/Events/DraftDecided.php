<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\AiItemDraft;
use App\Support\Drafts\DraftChannel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A reviewer accepted or rejected a draft. Co-reviewers looking at the
 * same draft are told it was decided and move on.
 */
final class DraftDecided implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $draftId,
        public readonly int $courseId,
        public readonly string $status,
        public readonly ?int $decidedBy,
    ) {}

    public static function fromDraft(AiItemDraft $draft): self
    {
        return new self($draft->id, $draft->course_id, $draft->status->value, $draft->decided_by);
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel(DraftChannel::name($this->courseId));
    }

    public function broadcastAs(): string
    {
        return 'draft.decided';
    }

    /**
     * @return array{draftId: int, status: string, decidedBy: int|null}
     */
    public function broadcastWith(): array
    {
        return [
            'draftId' => $this->draftId,
            'status' => $this->status,
            'decidedBy' => $this->decidedBy,
        ];
    }
}
