<?php

declare(strict_types=1);

namespace App\Actions\Drafts;

use App\Enums\DraftRejectionReason;
use App\Enums\DraftStatus;
use App\Models\AiItemDraft;
use App\Models\User;
use App\Support\Drafts\LiveDraftUpdates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An instructor rejects a pending draft with a reason code and an
 * optional note. Callers authorize (`CoursePolicy::manageItems`) first.
 */
final class RejectItemDraft
{
    public const MAX_NOTE = 500;

    public function __construct(private readonly LiveDraftUpdates $live) {}

    /**
     * @throws DraftAlreadyDecided
     * @throws ValidationException
     */
    public function handle(User $reviewer, AiItemDraft $draft, DraftRejectionReason $reason, ?string $note = null): AiItemDraft
    {
        $note = $note === null ? null : trim($note);
        if ($note !== null && mb_strlen($note, 'UTF-8') > self::MAX_NOTE) {
            throw ValidationException::withMessages(['note' => __('The note may have at most :max characters.', ['max' => self::MAX_NOTE])]);
        }

        $rejected = DB::transaction(function () use ($reviewer, $draft, $reason, $note): AiItemDraft {
            $locked = AiItemDraft::query()->whereKey($draft->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== DraftStatus::Pending) {
                throw new DraftAlreadyDecided;
            }

            $locked->forceFill([
                'status' => DraftStatus::Rejected,
                'reason_code' => $reason,
                'reason_note' => $note === '' ? null : $note,
                'decided_by' => $reviewer->id,
                'decided_at' => now(),
            ])->save();

            return $locked;
        });

        $this->live->decided($rejected);

        return $rejected;
    }
}
