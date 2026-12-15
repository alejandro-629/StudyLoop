<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExplanationFailureReason;
use App\Enums\ExplanationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A cached "Why?" explanation for one item version, written only from
 * the item's linked span and quoting it verbatim.
 *
 * @property int $id
 * @property int $course_id
 * @property int $item_id
 * @property int $item_version
 * @property int $deck_version_id
 * @property int|null $source_section_id
 * @property int|null $span_start
 * @property int|null $span_end
 * @property string|null $span_hash
 * @property ExplanationStatus $status
 * @property ExplanationFailureReason|null $failure_reason
 * @property list<string>|null $problems
 * @property string|null $explanation
 * @property string|null $quote
 * @property int|null $quote_start
 * @property int|null $quote_end
 * @property string $provider
 * @property string|null $model
 * @property string $prompt_version
 * @property string $prompt_sha256
 * @property int $attempts
 * @property int|null $requested_by
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiExplanation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'course_id',
        'item_id',
        'item_version',
        'deck_version_id',
        'source_section_id',
        'span_start',
        'span_end',
        'span_hash',
        'status',
        'failure_reason',
        'problems',
        'explanation',
        'quote',
        'quote_start',
        'quote_end',
        'provider',
        'model',
        'prompt_version',
        'prompt_sha256',
        'attempts',
        'requested_by',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_version' => 'integer',
            'span_start' => 'integer',
            'span_end' => 'integer',
            'status' => ExplanationStatus::class,
            'failure_reason' => ExplanationFailureReason::class,
            'problems' => 'array',
            'quote_start' => 'integer',
            'quote_end' => 'integer',
            'attempts' => 'integer',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * @return BelongsTo<SourceSection, $this>
     */
    public function sourceSection(): BelongsTo
    {
        return $this->belongsTo(SourceSection::class);
    }

    /**
     * Whether a learner asking now should queue it again: only after an
     * outage or an exhausted budget, and not sooner than
     * `studyloop.ai.explanation_retry_after_minutes` after it failed.
     */
    public function canRetry(): bool
    {
        return $this->status === ExplanationStatus::Failed
            && $this->failure_reason?->isRetryable() === true
            && ($this->finished_at === null
                || $this->finished_at->lte(now()->subMinutes(max(0, (int) config('studyloop.ai.explanation_retry_after_minutes')))));
    }
}
