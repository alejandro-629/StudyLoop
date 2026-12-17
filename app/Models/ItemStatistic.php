<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Analytics\ItemStatisticsRollup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One cohort's statistics for one item version, written by the nightly
 * rollup ({@see ItemStatisticsRollup}) and only
 * replaced by the next run.
 *
 * @property int $id
 * @property int $cohort_id
 * @property int $item_id
 * @property int $item_version
 * @property int $learners
 * @property int $first_correct
 * @property int $reviews
 * @property int $reviews_correct
 * @property bool $suppressed
 * @property int|null $difficulty_permille
 * @property int|null $discrimination_milli
 * @property int $discrimination_learners
 * @property string|null $discrimination_note
 * @property int $rules_version
 * @property Carbon $computed_through
 * @property Carbon $computed_at
 */
final class ItemStatistic extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'cohort_id',
        'item_id',
        'item_version',
        'learners',
        'first_correct',
        'reviews',
        'reviews_correct',
        'suppressed',
        'difficulty_permille',
        'discrimination_milli',
        'discrimination_learners',
        'discrimination_note',
        'rules_version',
        'computed_through',
        'computed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_version' => 'integer',
            'learners' => 'integer',
            'first_correct' => 'integer',
            'reviews' => 'integer',
            'reviews_correct' => 'integer',
            'suppressed' => 'boolean',
            'difficulty_permille' => 'integer',
            'discrimination_milli' => 'integer',
            'discrimination_learners' => 'integer',
            'rules_version' => 'integer',
            'computed_through' => 'immutable_datetime',
            'computed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
