<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiCallOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One model call: who it was for, which provider, model and prompt
 * version answered, how long it took and the tokens it used. Append-only.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $course_id
 * @property int|null $run_id
 * @property int|null $explanation_id
 * @property string $purpose
 * @property int $attempt
 * @property string $provider
 * @property string|null $sdk_provider
 * @property string|null $model
 * @property string $prompt_version
 * @property string $prompt_sha256
 * @property AiCallOutcome $outcome
 * @property string|null $error_class
 * @property int $input_tokens
 * @property int $output_tokens
 * @property bool $tokens_estimated
 * @property int $latency_ms
 * @property Carbon $created_at
 */
final class AiUsageRecord extends Model
{
    public const PURPOSE_ITEM_DRAFTS = 'item_drafts';

    public const PURPOSE_ITEM_EXPLANATIONS = 'item_explanations';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'organization_id',
        'course_id',
        'run_id',
        'explanation_id',
        'purpose',
        'attempt',
        'provider',
        'sdk_provider',
        'model',
        'prompt_version',
        'prompt_sha256',
        'outcome',
        'error_class',
        'input_tokens',
        'output_tokens',
        'tokens_estimated',
        'latency_ms',
    ];

    protected static function booted(): void
    {
        self::updating(function (): never {
            throw new LogicException('AI usage records are append-only.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt' => 'integer',
            'outcome' => AiCallOutcome::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'tokens_estimated' => 'boolean',
            'latency_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function totalTokens(): int
    {
        return $this->input_tokens + $this->output_tokens;
    }

    /**
     * @return BelongsTo<AiDraftRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AiDraftRun::class, 'run_id');
    }
}
