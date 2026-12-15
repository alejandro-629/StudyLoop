<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DisputeReason;
use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A learner's dispute of one card (item version) in a cohort.
 *
 * @property int $id
 * @property int $cohort_id
 * @property int $item_id
 * @property int $item_version
 * @property int $deck_version_id
 * @property int $user_id
 * @property int|null $review_log_id
 * @property DisputeReason $reason
 * @property string|null $note
 * @property DisputeStatus $status
 * @property DisputeResolution|null $resolution
 * @property string|null $resolution_note
 * @property int|null $resolver_id
 * @property Carbon|null $resolved_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Dispute extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'cohort_id',
        'item_id',
        'item_version',
        'deck_version_id',
        'user_id',
        'review_log_id',
        'reason',
        'note',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_version' => 'integer',
            'reason' => DisputeReason::class,
            'status' => DisputeStatus::class,
            'resolution' => DisputeResolution::class,
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function learner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolver_id');
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * @return BelongsTo<ReviewLog, $this>
     */
    public function reviewLog(): BelongsTo
    {
        return $this->belongsTo(ReviewLog::class);
    }

    /**
     * @return BelongsTo<Cohort, $this>
     */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }
}
