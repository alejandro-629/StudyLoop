<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A practice question in a course's item bank. Learners never read this
 * row directly: they see the snapshot stored in a published deck version.
 *
 * @property int $id
 * @property int $course_id
 * @property ItemType $type
 * @property string $prompt
 * @property list<string>|null $choices
 * @property array<string, mixed> $answer
 * @property int|null $source_section_id
 * @property int|null $span_start
 * @property int|null $span_end
 * @property string|null $span_hash
 * @property ItemStatus $status
 * @property ItemOrigin $origin
 * @property int $version
 */
final class Item extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'course_id',
        'type',
        'prompt',
        'choices',
        'answer',
        'source_section_id',
        'span_start',
        'span_end',
        'span_hash',
        'status',
        'origin',
        'version',
        'created_by',
        'updated_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ItemType::class,
            'status' => ItemStatus::class,
            'origin' => ItemOrigin::class,
            'choices' => 'array',
            'answer' => 'array',
            'span_start' => 'integer',
            'span_end' => 'integer',
            'version' => 'integer',
        ];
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
     * @return BelongsToMany<Deck, $this>
     */
    public function decks(): BelongsToMany
    {
        return $this->belongsToMany(Deck::class, 'deck_items')->withPivot('position');
    }

    public function hasSource(): bool
    {
        return $this->source_section_id !== null;
    }

    public function isRetired(): bool
    {
        return $this->status === ItemStatus::Retired;
    }
}
