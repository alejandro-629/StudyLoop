<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DraftFailureReason;
use App\Enums\DraftRunStatus;
use App\Enums\ItemType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An instructor's request to draft items from one section.
 *
 * @property int $id
 * @property int $course_id
 * @property int $source_section_id
 * @property int|null $requested_by
 * @property list<string> $requested_types
 * @property int $requested_count
 * @property string $section_hash
 * @property DraftRunStatus $status
 * @property DraftFailureReason|null $failure_reason
 * @property string $provider
 * @property string|null $model
 * @property string $prompt_version
 * @property string $prompt_sha256
 * @property int $attempts
 * @property int $valid_count
 * @property int $invalid_count
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
final class AiDraftRun extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'course_id',
        'source_section_id',
        'requested_by',
        'requested_types',
        'requested_count',
        'section_hash',
        'status',
        'failure_reason',
        'provider',
        'model',
        'prompt_version',
        'prompt_sha256',
        'attempts',
        'valid_count',
        'invalid_count',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_types' => 'array',
            'requested_count' => 'integer',
            'status' => DraftRunStatus::class,
            'failure_reason' => DraftFailureReason::class,
            'attempts' => 'integer',
            'valid_count' => 'integer',
            'invalid_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return list<ItemType>
     */
    public function types(): array
    {
        return array_values(array_filter(array_map(ItemType::tryFrom(...), $this->requested_types)));
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<SourceSection, $this>
     */
    public function sourceSection(): BelongsTo
    {
        return $this->belongsTo(SourceSection::class);
    }

    /**
     * @return HasMany<AiUsageRecord, $this>
     */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(AiUsageRecord::class, 'run_id');
    }

    /**
     * @return HasMany<AiItemDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(AiItemDraft::class, 'run_id');
    }
}
