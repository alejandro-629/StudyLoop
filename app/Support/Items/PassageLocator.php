<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\MaterialVersion;
use App\Models\SourceSection;
use Normalizer;

/**
 * Turns a passage an author copied from a section into code-point
 * offsets, so nobody has to count characters by hand. The passage is
 * normalized like stored material (NFC, LF line endings, trimmed); the
 * first occurrence inside the section wins.
 */
final class PassageLocator
{
    /**
     * @return array{start: int, end: int}|null null when the passage is blank or not in the section
     */
    public static function locate(MaterialVersion $version, SourceSection $section, string $passage): ?array
    {
        $needle = self::normalize($passage);
        $text = $version->normalized_text;

        if ($needle === '' || $text === null) {
            return null;
        }

        $sectionText = mb_substr($text, $section->start, $section->length(), 'UTF-8');
        $offset = mb_strpos($sectionText, $needle, 0, 'UTF-8');

        if ($offset === false) {
            return null;
        }

        $start = $section->start + $offset;

        return ['start' => $start, 'end' => $start + mb_strlen($needle, 'UTF-8')];
    }

    /**
     * The text an item's stored span points at, for showing it again in
     * the editor.
     */
    public static function excerpt(MaterialVersion $version, int $start, int $end): string
    {
        return mb_substr((string) $version->normalized_text, $start, max(0, $end - $start), 'UTF-8');
    }

    public static function normalize(string $passage): string
    {
        $normalized = Normalizer::normalize($passage, Normalizer::FORM_C);
        $passage = is_string($normalized) ? $normalized : $passage;

        return trim(str_replace(["\r\n", "\r"], "\n", $passage));
    }
}
