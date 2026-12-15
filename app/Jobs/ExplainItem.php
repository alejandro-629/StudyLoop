<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Ai\Explanations\ItemExplainer;
use App\Ai\ItemDrafts\DraftUsage;
use App\Ai\ItemDrafts\ItemDrafter;
use App\Enums\AiCallOutcome;
use App\Enums\ExplanationFailureReason;
use App\Enums\ExplanationStatus;
use App\Models\AiExplanation;
use App\Models\AiUsageRecord;
use App\Models\Course;
use App\Models\DeckVersion;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Support\Ai\TokenBudget;
use App\Support\Explanations\CheckedExplanation;
use App\Support\Explanations\ExplanationQuestion;
use App\Support\Explanations\ExplanationValidator;
use App\Support\Materials\TextHash;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one cached "Why?" explanation. The model sees the question as
 * learners saw it, its correct answer and the item's linked span, which
 * is re-read from the material and re-hashed first; a span that changed
 * is never sent. The answer is checked by {@see ExplanationValidator}:
 * usable → `ready` with the quote's offsets in the normalized text,
 * `covered: false` → `not_covered`, anything else → `failed`
 * (`invalid_output`, rule codes only). Provider errors are retried; after
 * the last attempt it fails as `model_unavailable`. Each call is recorded
 * in `ai_usage_records` and counts against the organization's budget.
 * The result is written only while the row is still pending, so a
 * duplicated job stores it once.
 */
final class ExplainItem implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Same reasoning as {@see DraftItemsForSection::$timeout}. */
    public int $timeout = 240;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $explanationId)
    {
        $this->onQueue((string) config('studyloop.queues.ai'));
    }

    public function handle(ItemExplainer $explainer, ExplanationValidator $validator, TokenBudget $budget): void
    {
        $explanation = AiExplanation::query()->find($this->explanationId);

        if ($explanation === null || $explanation->status !== ExplanationStatus::Pending) {
            return;
        }

        $explanation->forceFill(['attempts' => min(255, $explanation->attempts + 1)])->save();

        $course = Course::query()->find($explanation->course_id);
        $item = $this->snapshotItem($explanation);
        $passage = $this->verifiedSpan($explanation);
        $section = SourceSection::query()->find($explanation->source_section_id);

        if ($course === null || $item === null || $passage === null || $section === null) {
            $this->finish($explanation, ExplanationStatus::Failed, ExplanationFailureReason::SourceChanged);

            return;
        }

        if ($budget->exhausted($course->organization_id)) {
            $this->finish($explanation, ExplanationStatus::Failed, ExplanationFailureReason::BudgetExhausted);

            return;
        }

        $startedAt = hrtime(true);

        try {
            $response = $explainer->explain($explanation->provider, $section->heading, $passage, ExplanationQuestion::fromSnapshot($item));
        } catch (Throwable $error) {
            $this->recordUsage($explanation, $course, $startedAt, AiCallOutcome::Error, null, new DraftUsage, $error::class);

            throw $error;
        }

        $checked = $validator->check($response->answer, $passage);
        $this->recordUsage(
            $explanation,
            $course,
            $startedAt,
            $checked->isInvalid() ? AiCallOutcome::InvalidOutput : AiCallOutcome::Answered,
            $response->model,
            $response->usage,
        );

        $this->store($explanation, $checked, $response->model);
    }

    /**
     * Called by the queue after the last attempt failed.
     */
    public function failed(?Throwable $exception): void
    {
        $explanation = AiExplanation::query()->find($this->explanationId);

        if ($explanation !== null && $explanation->status === ExplanationStatus::Pending) {
            $this->finish($explanation, ExplanationStatus::Failed, ExplanationFailureReason::ModelUnavailable);
        }

        Log::warning('ai_explanation.failed', ['explanation' => $this->explanationId, 'exception' => $exception === null ? null : $exception::class]);
    }

    private function store(AiExplanation $explanation, CheckedExplanation $checked, string $model): void
    {
        DB::transaction(function () use ($explanation, $checked, $model): void {
            $locked = AiExplanation::query()->whereKey($explanation->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== ExplanationStatus::Pending) {
                return;
            }

            $quoteStart = $checked->isUsable() ? (int) $locked->span_start + (int) $checked->quoteOffset : null;

            $locked->forceFill([
                'status' => match (true) {
                    $checked->isUsable() => ExplanationStatus::Ready,
                    $checked->isInvalid() => ExplanationStatus::Failed,
                    default => ExplanationStatus::NotCovered,
                },
                'failure_reason' => $checked->isInvalid() ? ExplanationFailureReason::InvalidOutput : null,
                'problems' => $checked->isInvalid() ? $checked->problemCodes() : null,
                'explanation' => $checked->explanation,
                'quote' => $checked->quote,
                'quote_start' => $quoteStart,
                'quote_end' => $quoteStart === null ? null : $quoteStart + mb_strlen((string) $checked->quote, 'UTF-8'),
                'model' => mb_substr($model, 0, 120),
                'finished_at' => now(),
            ])->save();
        });

        if ($checked->isInvalid()) {
            // Rule codes only: the answer may echo course content.
            Log::info('ai_explanation.invalid', ['explanation' => $explanation->id, 'rules' => $checked->problemCodes()]);
        }
    }

    /**
     * The item as published in the snapshot the explanation was asked for.
     *
     * @return array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null, answer: array<string, mixed>}|null
     */
    private function snapshotItem(AiExplanation $explanation): ?array
    {
        $version = DeckVersion::query()->find($explanation->deck_version_id);

        foreach ($version->items ?? [] as $item) {
            if ($item['item_id'] === $explanation->item_id && $item['item_version'] === $explanation->item_version) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The cited span, provided its section and the span itself still
     * match their stored hashes.
     */
    private function verifiedSpan(AiExplanation $explanation): ?string
    {
        $section = SourceSection::query()->find($explanation->source_section_id);
        $text = $section === null ? null : MaterialVersion::query()->whereKey($section->material_version_id)->value('normalized_text');

        if ($section === null || ! is_string($text) || ! $section->matchesText($text)
            || $explanation->span_start === null || $explanation->span_end === null || $explanation->span_hash === null
            || $explanation->span_start < $section->start || $explanation->span_end > $section->end
            || $explanation->span_end <= $explanation->span_start) {
            return null;
        }

        $span = mb_substr($text, $explanation->span_start, $explanation->span_end - $explanation->span_start, 'UTF-8');

        return hash_equals($explanation->span_hash, TextHash::of($span)) ? $span : null;
    }

    private function finish(AiExplanation $explanation, ExplanationStatus $status, ?ExplanationFailureReason $reason): void
    {
        $explanation->forceFill([
            'status' => $status,
            'failure_reason' => $reason,
            'finished_at' => now(),
        ])->save();
    }

    private function recordUsage(
        AiExplanation $explanation,
        Course $course,
        int|float $startedAt,
        AiCallOutcome $outcome,
        ?string $model,
        DraftUsage $usage,
        ?string $errorClass = null,
    ): void {
        $settings = $explanation->provider === 'mock' ? null : ItemDrafter::settings($explanation->provider);
        $model ??= $settings['model'] ?? null;

        AiUsageRecord::query()->create([
            'organization_id' => $course->organization_id,
            'course_id' => $course->id,
            'explanation_id' => $explanation->id,
            'purpose' => AiUsageRecord::PURPOSE_ITEM_EXPLANATIONS,
            'attempt' => $explanation->attempts,
            'provider' => $explanation->provider,
            'sdk_provider' => $settings['sdk_provider'] ?? null,
            'model' => $model === null ? null : mb_substr($model, 0, 120),
            'prompt_version' => $explanation->prompt_version,
            'prompt_sha256' => $explanation->prompt_sha256,
            'outcome' => $outcome,
            'error_class' => $errorClass === null ? null : mb_substr($errorClass, 0, 160),
            'input_tokens' => max(0, $usage->inputTokens),
            'output_tokens' => max(0, $usage->outputTokens),
            'tokens_estimated' => $usage->estimated,
            'latency_ms' => (int) round((hrtime(true) - $startedAt) / 1_000_000),
        ]);
    }
}
