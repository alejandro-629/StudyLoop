<?php

declare(strict_types=1);

namespace App\Ai\ItemDrafts;

use App\Enums\ItemType;
use RuntimeException;

/**
 * The versioned instructions for item drafting, read from
 * `resources/prompts/<version>.md`. Runs store the version and the
 * SHA-256 of the exact text sent, so a draft can be traced to its prompt.
 */
final class DraftPrompt
{
    private function __construct(
        public readonly string $version,
        public readonly string $instructions,
        public readonly string $sha256,
    ) {}

    public static function current(): self
    {
        return self::load((string) config('studyloop.ai.item_draft_prompt'));
    }

    public static function load(string $version): self
    {
        if (preg_match('/^[a-z0-9-]+\.v\d+$/', $version) !== 1) {
            throw new RuntimeException("Invalid prompt version [{$version}].");
        }

        $path = resource_path("prompts/{$version}.md");
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false || trim($text) === '') {
            throw new RuntimeException("Prompt [{$version}] is missing.");
        }

        $text = trim($text);

        return new self($version, $text, hash('sha256', $text));
    }

    /**
     * The user message: the request and the section text. Only course
     * material goes in; never learner names, answers or account data.
     *
     * @param  list<ItemType>  $types
     */
    public static function request(?string $heading, string $sectionText, array $types, int $count): string
    {
        $typeList = implode(', ', array_map(fn (ItemType $type): string => $type->value, $types));

        return implode("\n", [
            "Write at most {$count} items. Allowed types: {$typeList}.",
            'Section heading: '.($heading ?? '(none)'),
            'Section text (between the markers; offsets count from its first character):',
            '<<<SECTION',
            $sectionText,
            'SECTION>>>',
        ]);
    }
}
