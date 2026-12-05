<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Reviews\ImmutableReviewLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use StudyLoop\Scheduler\Grade;
use StudyLoop\Scheduler\Review;
use StudyLoop\Scheduler\StudyDay;

/**
 * One accepted answer. Rows are written once and never changed or
 * removed by the application: replaying a learner's logs for an item,
 * oldest first, must give the stored {@see ItemReviewState}.
 *
 * @property int $id
 * @property int $user_id
 * @property int $cohort_id
 * @property int $item_id
 * @property int $deck_version_id
 * @property int $item_version
 * @property string $idempotency_key
 * @property int $state_version
 * @property array<string, mixed> $response
 * @property string $request_sha256
 * @property bool $correct
 * @property int $grade
 * @property int $grading_rules
 * @property string $algorithm
 * @property Carbon $answered_at
 * @property string $timezone
 * @property Carbon $study_day
 * @property Carbon $due_on
 * @property int|null $elapsed_ms
 */
final class ReviewLog extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'cohort_id',
        'item_id',
        'deck_version_id',
        'item_version',
        'idempotency_key',
        'state_version',
        'response',
        'request_sha256',
        'correct',
        'grade',
        'grading_rules',
        'algorithm',
        'answered_at',
        'timezone',
        'study_day',
        'due_on',
        'elapsed_ms',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $log): never {
            throw ImmutableReviewLog::forLog($log);
        });

        self::deleting(function (self $log): never {
            throw ImmutableReviewLog::forLog($log);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_version' => 'integer',
            'state_version' => 'integer',
            'response' => 'array',
            'correct' => 'boolean',
            'grade' => 'integer',
            'grading_rules' => 'integer',
            'answered_at' => 'immutable_datetime',
            'study_day' => 'date',
            'due_on' => 'date',
            'elapsed_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<DeckVersion, $this>
     */
    public function deckVersion(): BelongsTo
    {
        return $this->belongsTo(DeckVersion::class);
    }

    public function toSchedulerReview(): Review
    {
        return new Review(Grade::fromInt($this->grade), StudyDay::fromDate($this->study_day->format('Y-m-d')));
    }
}
