<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A cohort's set of items. The deck's item list is a working copy for
 * staff; learners only ever see the latest published deck version.
 *
 * @property int $id
 * @property int $cohort_id
 * @property int $course_id
 * @property string $title
 */
final class Deck extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'cohort_id',
        'course_id',
        'title',
        'created_by',
    ];

    /**
     * @return BelongsTo<Cohort, $this>
     */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsToMany<Item, $this>
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'deck_items')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    /**
     * @return HasMany<DeckVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(DeckVersion::class)->orderBy('version');
    }

    /**
     * @return HasOne<DeckVersion, $this>
     */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(DeckVersion::class)->ofMany('version', 'max');
    }
}
