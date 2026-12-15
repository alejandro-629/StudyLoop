<?php

declare(strict_types=1);

namespace App\Actions\Disputes;

use App\Actions\Reviews\ItemNotReviewable;
use App\Enums\DisputeReason;
use App\Enums\DisputeStatus;
use App\Models\Cohort;
use App\Models\Dispute;
use App\Models\ReviewLog;
use App\Models\User;
use App\Support\Disputes\DisputeText;
use App\Support\Reviews\CardSnapshot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A learner disputes a card they have answered, as it was shown to them
 * (the item version in one of the cohort's published deck versions). One
 * dispute per learner and item version; it goes to the cohort's TA queue.
 */
final class OpenDispute
{
    /**
     * @throws ItemNotReviewable when the card is not in one of the cohort's published decks
     * @throws DisputeNotAllowed when the learner has not answered it or already disputed it
     * @throws ValidationException when the note is missing or too long
     */
    public function handle(User $learner, Cohort $cohort, int $deckVersionId, int $itemId, DisputeReason $reason, ?string $note): Dispute
    {
        Gate::forUser($learner)->authorize('dispute', $cohort);

        $note = DisputeText::clean($note);
        if ($note === null && $reason->needsNote()) {
            throw ValidationException::withMessages(['note' => __('Tell us what is wrong with the card.')]);
        }

        $item = CardSnapshot::find($cohort, $deckVersionId, $itemId);

        $answer = ReviewLog::query()
            ->where('user_id', $learner->id)
            ->where('cohort_id', $cohort->id)
            ->where('item_id', $itemId)
            ->where('item_version', $item['item_version'])
            ->latest('answered_at')
            ->latest('id')
            ->first();

        if ($answer === null) {
            throw new DisputeNotAllowed(__('Answer this card before disputing it.'));
        }

        try {
            return Dispute::query()->create([
                'cohort_id' => $cohort->id,
                'item_id' => $itemId,
                'item_version' => $item['item_version'],
                'deck_version_id' => $deckVersionId,
                'user_id' => $learner->id,
                'review_log_id' => $answer->id,
                'reason' => $reason,
                'note' => $note,
                'status' => DisputeStatus::Open,
            ])->refresh();
        } catch (UniqueConstraintViolationException) {
            throw new DisputeNotAllowed(__('You already disputed this card.'));
        }
    }
}
