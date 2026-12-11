<?php

declare(strict_types=1);

namespace App\Support\Drafts;

use App\Enums\DraftStatus;
use App\Enums\ItemStatus;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\Item;
use App\Support\Items\AnswerNormalizer;
use App\Support\Items\ClozeText;

/**
 * Finds prompts that say nearly the same as one already in the course:
 * any non-retired item, any draft waiting for review or accepted, and
 * drafts added earlier in the same run. Similarity is the Jaccard index
 * of the normalized word sets (case, accents and punctuation ignored;
 * cloze gaps masked).
 */
final class NearDuplicates
{
    /** @var list<array{label: string, words: array<string, true>}> */
    private array $known = [];

    public function __construct(private readonly float $threshold) {}

    public static function forCourse(Course $course, float $threshold): self
    {
        $index = new self($threshold);

        Item::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', ItemStatus::Retired->value)
            ->orderBy('id')
            ->get(['id', 'prompt'])
            ->each(fn (Item $item) => $index->add($item->prompt, __('item #:id', ['id' => $item->id])));

        AiItemDraft::query()
            ->where('course_id', $course->id)
            ->whereIn('status', [DraftStatus::Pending->value, DraftStatus::Accepted->value])
            ->orderBy('id')
            ->get(['id', 'payload'])
            ->each(function (AiItemDraft $draft) use ($index): void {
                $prompt = $draft->payload['prompt'] ?? null;
                if (is_string($prompt)) {
                    $index->add($prompt, __('draft #:id', ['id' => $draft->id]));
                }
            });

        return $index;
    }

    public function add(string $prompt, string $label): void
    {
        $words = self::words($prompt);

        if ($words !== []) {
            $this->known[] = ['label' => $label, 'words' => $words];
        }
    }

    /**
     * The label of the first known prompt at or above the threshold.
     */
    public function match(string $prompt): ?string
    {
        $words = self::words($prompt);

        if ($words === []) {
            return null;
        }

        foreach ($this->known as $known) {
            if (self::similarity($words, $known['words']) >= $this->threshold) {
                return $known['label'];
            }
        }

        return null;
    }

    public static function similarityOf(string $a, string $b): float
    {
        return self::similarity(self::words($a), self::words($b));
    }

    /**
     * @param  array<string, true>  $a
     * @param  array<string, true>  $b
     */
    private static function similarity(array $a, array $b): float
    {
        $union = count($a + $b);

        return $union === 0 ? 0.0 : count(array_intersect_key($a, $b)) / $union;
    }

    /**
     * @return array<string, true>
     */
    private static function words(string $prompt): array
    {
        $normalized = AnswerNormalizer::normalize(ClozeText::masked($prompt));
        $words = [];

        foreach (explode(' ', $normalized) as $word) {
            if ($word !== '') {
                $words[$word] = true;
            }
        }

        return $words;
    }
}
