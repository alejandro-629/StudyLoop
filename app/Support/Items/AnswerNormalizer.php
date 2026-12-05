<?php

declare(strict_types=1);

namespace App\Support\Items;

use Normalizer;

/**
 * Normal form used to compare answers. Authoring uses it to refuse
 * accepted answers and choices that only differ in these ways, and
 * grading compares a learner's answer with it, so both always agree.
 *
 * Steps, in this order (rules version {@see self::RULES_VERSION}):
 *
 * 1. Full Unicode case folding — `Straße` → `strasse`, `ΣΟΦΟΣ` → `σοφοσ`.
 * 2. Compatibility decomposition (NFKD) and removal of combining marks —
 *    `nó` → `no`, `ﬁ` → `fi`, `İ` → `i`.
 * 3. Invisible format characters are dropped — soft hyphen, zero-width
 *    space/joiner, byte order mark — so `co\u{AD}operate` is `cooperate`.
 * 4. Latin letters that have no decomposition are spelled with their base
 *    letters — `ø` → `o`, `ł` → `l`, `đ`/`ð` → `d`, `ħ` → `h`, `ı` → `i`,
 *    `æ` → `ae`, `œ` → `oe`, `þ` → `th`.
 * 5. Every run of punctuation becomes one space; whitespace is collapsed
 *    and trimmed. Symbols (`+`, `=`, `$`, `°`) and digits are kept.
 *
 * The result is NFC. The function is pure: same input, same output, on
 * every machine — it does not depend on locale settings.
 */
final class AnswerNormalizer
{
    /** Bump when a step changes; review logs record which rules graded them. */
    public const RULES_VERSION = 2;

    /** @var array<string, string> */
    private const LETTERS = [
        'ø' => 'o',
        'ł' => 'l',
        'đ' => 'd',
        'ð' => 'd',
        'ħ' => 'h',
        'ı' => 'i',
        'ŧ' => 't',
        'æ' => 'ae',
        'œ' => 'oe',
        'þ' => 'th',
    ];

    public static function normalize(string $text): string
    {
        $text = self::valid($text);
        $text = mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');

        $decomposed = Normalizer::normalize($text, Normalizer::FORM_KD);
        $text = is_string($decomposed) ? $decomposed : $text;

        $text = (string) preg_replace('/[\p{M}\p{Cf}]+/u', '', $text);
        $text = strtr($text, self::LETTERS);
        $text = (string) preg_replace('/\p{P}+/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        $composed = Normalizer::normalize(trim($text), Normalizer::FORM_C);

        return is_string($composed) ? $composed : trim($text);
    }

    public static function equivalent(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    /**
     * Invalid UTF-8 would make every `/u` pattern fail and return null;
     * replace broken sequences first so the result stays deterministic.
     */
    private static function valid(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
