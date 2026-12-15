<?php

declare(strict_types=1);

namespace App\Actions\Explanations;

use App\Actions\Reviews\ItemNotReviewable;
use App\Ai\Explanations\ExplanationPrompt;
use App\Enums\ExplanationFailureReason;
use App\Enums\ExplanationStatus;
use App\Jobs\ExplainItem;
use App\Models\AiExplanation;
use App\Models\Cohort;
use App\Models\ReviewLog;
use App\Models\User;
use App\Support\Reviews\CardSnapshot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;

/**
 * A learner's "Why?" on a card they have answered. Returns the cached
 * explanation of the item version they were shown, creating and queueing
 * it on first use; every later learner gets the same row without a model
 * call. An item without a linked span is "not covered" straight away.
 * A failed explanation is queued again only when the failure was an
 * outage or an exhausted budget ({@see AiExplanation::canRetry()}).
 */
final class RequestExplanation
{
    /**
     * @throws ItemNotReviewable when the card is not in one of the cohort's published decks
     * @throws ExplanationNotAvailable when the learner has not answered the card
     */
    public function handle(User $learner, Cohort $cohort, int $deckVersionId, int $itemId): AiExplanation
    {
        Gate::forUser($learner)->authorize('review', $cohort);

        $item = CardSnapshot::find($cohort, $deckVersionId, $itemId);

        $answered = ReviewLog::query()
            ->where('user_id', $learner->id)
            ->where('cohort_id', $cohort->id)
            ->where('item_id', $itemId)
            ->exists();

        if (! $answered) {
            throw new ExplanationNotAvailable('Answer this card before asking why.');
        }

        $prompt = ExplanationPrompt::current();
        $key = ['item_id' => $itemId, 'item_version' => $item['item_version'], 'prompt_version' => $prompt->version];

        $existing = AiExplanation::query()->where($key)->first();
        if ($existing !== null) {
            return $this->retryIfDue($existing);
        }

        $source = $item['source'] ?? null;

        try {
            $explanation = AiExplanation::query()->create([
                ...$key,
                'course_id' => $cohort->course_id,
                'deck_version_id' => $deckVersionId,
                'source_section_id' => $source['section_id'] ?? null,
                'span_start' => $source['start'] ?? null,
                'span_end' => $source['end'] ?? null,
                'span_hash' => $source['hash'] ?? null,
                'status' => $source === null ? ExplanationStatus::NotCovered : ExplanationStatus::Pending,
                'failure_reason' => $source === null ? ExplanationFailureReason::NoSource : null,
                'provider' => (string) config('studyloop.ai.provider'),
                'prompt_sha256' => $prompt->sha256,
                'requested_by' => $learner->id,
                'finished_at' => $source === null ? now() : null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another learner asked at the same moment; theirs is queued.
            return AiExplanation::query()->where($key)->sole();
        }

        if ($explanation->status === ExplanationStatus::Pending) {
            ExplainItem::dispatch($explanation->id);
        }

        return $explanation->refresh();
    }

    private function retryIfDue(AiExplanation $explanation): AiExplanation
    {
        if (! $explanation->canRetry()) {
            return $explanation;
        }

        // Only the request that moves it back to pending queues the job.
        $moved = AiExplanation::query()
            ->whereKey($explanation->id)
            ->where('status', ExplanationStatus::Failed->value)
            ->where('failure_reason', $explanation->failure_reason?->value)
            ->update([
                'status' => ExplanationStatus::Pending->value,
                'failure_reason' => null,
                'provider' => (string) config('studyloop.ai.provider'),
                'finished_at' => null,
                'updated_at' => now(),
            ]);

        if ($moved === 1) {
            ExplainItem::dispatch($explanation->id);
        }

        return $explanation->refresh();
    }
}
