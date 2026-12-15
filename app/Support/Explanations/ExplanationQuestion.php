<?php

declare(strict_types=1);

namespace App\Support\Explanations;

use App\Enums\ItemType;
use App\Support\Items\ClozeText;

/**
 * What an explanation model is told about an item: the question as
 * learners saw it (cloze gaps masked), the choices of a multiple-choice
 * item and the correct answer, one entry per answer part (a cloze gap)
 * with its accepted alternatives. Built from a published snapshot.
 */
final class ExplanationQuestion
{
    /**
     * @param  list<string>  $choices
     * @param  list<list<string>>  $answers
     */
    public function __construct(
        public readonly string $text,
        public readonly array $choices,
        public readonly array $answers,
    ) {}

    /**
     * @param  array{type: string, prompt: string, choices: list<string>|null, answer: array<string, mixed>}  $item
     */
    public static function fromSnapshot(array $item): self
    {
        $answer = $item['answer'];

        return match (ItemType::from($item['type'])) {
            ItemType::MultipleChoice => new self(
                $item['prompt'],
                $item['choices'] ?? [],
                [[(string) (($item['choices'] ?? [])[$answer['correct_index'] ?? -1] ?? '')]],
            ),
            ItemType::Cloze => new self(
                ClozeText::masked($item['prompt']),
                [],
                self::strings($answer['blanks'] ?? array_map(ClozeText::alternatives(...), ClozeText::gaps($item['prompt']))),
            ),
            ItemType::ShortAnswer => new self($item['prompt'], [], self::strings([$answer['accepted'] ?? []])),
        };
    }

    /**
     * "ETag or entity tag; revalidate".
     */
    public function answerText(): string
    {
        return implode('; ', array_map(fn (array $alternatives): string => implode(' or ', $alternatives), $this->answers));
    }

    /**
     * Every accepted alternative of every part.
     *
     * @return list<string>
     */
    public function alternatives(): array
    {
        return array_merge([], ...$this->answers);
    }

    /**
     * @return list<list<string>>
     */
    private static function strings(mixed $parts): array
    {
        $clean = [];
        foreach (is_array($parts) ? $parts : [] as $part) {
            $clean[] = array_values(array_filter(is_array($part) ? $part : [], fn (mixed $value): bool => is_string($value) && trim($value) !== ''));
        }

        return $clean;
    }
}
