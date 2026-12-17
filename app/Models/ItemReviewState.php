<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Reviews\SubmitReview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use StudyLoop\Scheduler\FsrsMemory;
use StudyLoop\Scheduler\ReviewState;
use StudyLoop\Scheduler\StudyDay;

/**
 * A learner's stored scheduling state for one item in one cohort. Only
 * {@see SubmitReview} writes it, together with the
 * review log row that produced it.
 *
 * @property int $id
 * @property int $user_id
 * @property int $cohort_id
 * @property int $item_id
 * @property string $algorithm
 * @property int $repetitions
 * @property int $interval_days
 * @property int $ease_hundredths
 * @property int|null $stability_microdays
 * @property int|null $difficulty_millionths
 * @property Carbon|null $due_on
 * @property Carbon|null $last_reviewed_on
 * @property int $review_count
 * @property int $version
 */
final class ItemReviewState extends Model
{
    protected $table = 'review_states';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'cohort_id',
        'item_id',
        'algorithm',
        'repetitions',
        'interval_days',
        'ease_hundredths',
        'stability_microdays',
        'difficulty_millionths',
        'due_on',
        'last_reviewed_on',
        'review_count',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'repetitions' => 'integer',
            'interval_days' => 'integer',
            'ease_hundredths' => 'integer',
            'stability_microdays' => 'integer',
            'difficulty_millionths' => 'integer',
            'due_on' => 'date',
            'last_reviewed_on' => 'date',
            'review_count' => 'integer',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function toSchedulerState(): ReviewState
    {
        return new ReviewState(
            repetitions: $this->repetitions,
            intervalDays: $this->interval_days,
            easeHundredths: $this->ease_hundredths,
            dueOn: $this->due_on === null ? null : StudyDay::fromDate($this->due_on->format('Y-m-d')),
            lastReviewedOn: $this->last_reviewed_on === null ? null : StudyDay::fromDate($this->last_reviewed_on->format('Y-m-d')),
            reviewCount: $this->review_count,
            memory: $this->stability_microdays === null || $this->difficulty_millionths === null
                ? null
                : new FsrsMemory($this->stability_microdays, $this->difficulty_millionths),
        );
    }

    /**
     * Column values for a scheduler state.
     *
     * @return array{repetitions: int, interval_days: int, ease_hundredths: int, stability_microdays: int|null, difficulty_millionths: int|null, due_on: string|null, last_reviewed_on: string|null, review_count: int}
     */
    public static function columnsFor(ReviewState $state): array
    {
        return [
            'repetitions' => $state->repetitions,
            'interval_days' => $state->intervalDays,
            'ease_hundredths' => $state->easeHundredths,
            'stability_microdays' => $state->memory?->stabilityMicrodays,
            'difficulty_millionths' => $state->memory?->difficultyMillionths,
            'due_on' => $state->dueOn?->toString(),
            'last_reviewed_on' => $state->lastReviewedOn?->toString(),
            'review_count' => $state->reviewCount,
        ];
    }
}
