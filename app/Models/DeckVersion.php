<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ItemType;
use App\Support\Items\ClozeText;
use App\Support\Items\ImmutableDeckVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A published, immutable snapshot of a deck. `items` keeps every item's
 * content (prompt, choices, answer key, source span) exactly as it was
 * when the version was published, so later edits to the item bank never
 * change what a learner was shown.
 *
 * @phpstan-type SnapshotItem array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null, answer: array<string, mixed>, source: array{section_id: int, start: int, end: int, hash: string}|null}
 *
 * @property int $id
 * @property int $deck_id
 * @property int $version
 * @property list<SnapshotItem> $items
 * @property int $item_count
 * @property string $content_sha256
 * @property int|null $published_by
 * @property Carbon $published_at
 */
final class DeckVersion extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'deck_id',
        'version',
        'items',
        'item_count',
        'content_sha256',
        'published_by',
        'published_at',
    ];

    protected static function booted(): void
    {
        self::updating(function (self $version): never {
            throw ImmutableDeckVersion::forVersion($version);
        });

        self::deleting(function (self $version): never {
            throw ImmutableDeckVersion::forVersion($version);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'items' => 'array',
            'item_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Deck, $this>
     */
    public function deck(): BelongsTo
    {
        return $this->belongsTo(Deck::class);
    }

    /**
     * The snapshot as a learner may see it before answering: no answer
     * keys, and cloze gaps masked.
     *
     * @return list<array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null}>
     */
    public function itemsForLearner(): array
    {
        return array_map(fn (array $item): array => [
            'item_id' => $item['item_id'],
            'item_version' => $item['item_version'],
            'type' => $item['type'],
            'prompt' => $item['type'] === ItemType::Cloze->value ? ClozeText::masked($item['prompt']) : $item['prompt'],
            'choices' => $item['choices'],
        ], $this->items);
    }
}
