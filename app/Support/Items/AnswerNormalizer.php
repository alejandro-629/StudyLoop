<?php

declare(strict_types=1);

namespace App\Support\Items;

use Normalizer;

/**
 * Normal form used to compare answers: case-folded, diacritics removed,
 * punctuation turned into spaces, whitespace collapsed. "No-Store",
 * "no store" and "  nó  store. " all compare equal. Authoring uses it to
 * reject accepted answers and choices that only differ in these ways;
 * grading will use the same function.
 */
final class AnswerNormalizer
{
    public static function normalize(string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_KD);
        $text = is_string($decomposed) ? $decomposed : $text;

        $text = (string) preg_replace('/\p{M}+/u', '', $text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = (string) preg_replace('/\p{P}+/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        $composed = Normalizer::normalize(trim($text), Normalizer::FORM_C);

        return is_string($composed) ? $composed : trim($text);
    }

    public static function equivalent(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }
}
