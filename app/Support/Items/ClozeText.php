<?php

declare(strict_types=1);

namespace App\Support\Items;

/**
 * Cloze prompts mark each gap with double braces. A gap may list
 * alternative accepted answers separated by "|":
 * "The {{no-store|no store}} directive forbids caching."
 */
final class ClozeText
{
    private const GAP = '/\{\{(.*?)\}\}/su';

    public const MASK = '_____';

    /**
     * Raw contents of each gap, in order.
     *
     * @return list<string>
     */
    public static function gaps(string $prompt): array
    {
        preg_match_all(self::GAP, $prompt, $matches);

        return $matches[1];
    }

    /**
     * Whether braces are left over once all well-formed gaps are removed
     * (an unclosed "{{", a stray "}}" or a nested gap).
     */
    public static function hasStrayBraces(string $prompt): bool
    {
        $rest = (string) preg_replace(self::GAP, '', $prompt);

        return str_contains($rest, '{{') || str_contains($rest, '}}');
    }

    /**
     * Alternatives of one gap, trimmed, empty ones kept so callers can
     * report them.
     *
     * @return list<string>
     */
    public static function alternatives(string $gap): array
    {
        return array_map(trim(...), explode('|', $gap));
    }

    public static function masked(string $prompt): string
    {
        return (string) preg_replace(self::GAP, self::MASK, $prompt);
    }
}
