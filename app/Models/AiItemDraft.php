<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DraftProblem;
use App\Enums\DraftRejectionReason;
use App\Enums\DraftStatus;
use App\Enums\ItemType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One item proposed by the drafting model. It never reaches learners by
 * itself: accepting it creates a draft item in the bank.
 *
 * @property int $id
 * @property int $run_id
 * @property int $course_id
 * @property int $source_section_id
 * @property int $position
 * @property ItemType|null $type
 * @property array<string, mixed> $payload
 * @property int|null $span_start
 * @property int|null $span_end
 * @property string|null $span_hash
 * @property DraftStatus $status
 * @property list<array{rule: string, message: string}>|null $problems
 * @property string|null $model
 * @property string $prompt_version
 * @property int|null $item_id
 * @property bool $edited
 * @property DraftRejectionReason|null $reason_code
 * @property string|null $reason_note
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 */
final class AiItemDraft extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'run_id',
        'course_id',
        'source_section_id',
        'position',
        'type',
        'payload',
        'span_start',
        'span_end',
        'span_hash',
        'status',
        'problems',
        'model',
        'prompt_version',
        'item_id',
        'edited',
        'reason_code',
        'reason_note',
        'decided_by',
        'decided_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ItemType::class,
            'payload' => 'array',
            'span_start' => 'integer',
            'span_end' => 'integer',
            'status' => DraftStatus::class,
            'problems' => 'array',
            'position' => 'integer',
            'edited' => 'boolean',
            'reason_code' => DraftRejectionReason::class,
            'decided_at' => 'datetime',
        ];
    }

    /**
     * @return list<DraftProblem>
     */
    public function problemCodes(): array
    {
        return array_values(array_filter(array_map(
            fn (array $problem): ?DraftProblem => DraftProblem::tryFrom($problem['rule']),
            $this->problems ?? [],
        )));
    }

    /**
     * @return BelongsTo<AiDraftRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AiDraftRun::class, 'run_id');
    }

    /**
     * @return BelongsTo<SourceSection, $this>
     */
    public function sourceSection(): BelongsTo
    {
        return $this->belongsTo(SourceSection::class);
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
