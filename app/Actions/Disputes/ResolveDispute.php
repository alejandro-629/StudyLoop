<?php

declare(strict_types=1);

namespace App\Actions\Disputes;

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\ItemStatus;
use App\Models\Dispute;
use App\Models\Item;
use App\Models\User;
use App\Support\Disputes\DisputeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A TA, instructor or org admin decides an open dispute with an outcome
 * and a note, once. "Retire the card" retires the item in the same
 * transaction, so it leaves every learner's review queue; "needs a
 * correction" leaves the card in place for an instructor to edit and
 * publish again.
 */
final class ResolveDispute
{
    /**
     * @throws DisputeAlreadyDecided
     * @throws ValidationException when the note is missing or too long
     */
    public function handle(User $resolver, Dispute $dispute, DisputeResolution $resolution, ?string $note): Dispute
    {
        $cohort = $dispute->cohort()->sole();
        Gate::forUser($resolver)->authorize('resolveDisputes', $cohort);

        $note = DisputeText::clean($note, 'resolutionNote');
        if ($note === null) {
            throw ValidationException::withMessages(['resolutionNote' => __('Explain the decision to the learner.')]);
        }

        return DB::transaction(function () use ($resolver, $dispute, $resolution, $note): Dispute {
            $locked = Dispute::query()->whereKey($dispute->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== DisputeStatus::Open) {
                throw new DisputeAlreadyDecided;
            }

            $locked->forceFill([
                'status' => $resolution->status(),
                'resolution' => $resolution,
                'resolution_note' => $note,
                'resolver_id' => $resolver->id,
                'resolved_at' => now(),
            ])->save();

            if ($resolution === DisputeResolution::RetireItem) {
                Item::query()->whereKey($locked->item_id)->update([
                    'status' => ItemStatus::Retired->value,
                    'updated_at' => now(),
                ]);
            }

            return $locked;
        });
    }
}
