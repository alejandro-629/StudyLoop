<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Item;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Support\Materials\SectionHashMismatch;
use App\Support\Materials\TextHash;

/**
 * Re-checks an item's cited passage: the section still exists, still
 * matches its own hash, and the span still reads the text whose hash was
 * stored with the item.
 */
final class SourceSpan
{
    public static function isIntact(Item $item): bool
    {
        if (! $item->hasSource()) {
            return true;
        }

        $section = SourceSection::query()->find($item->source_section_id);
        $text = $section === null ? null : MaterialVersion::query()->whereKey($section->material_version_id)->value('normalized_text');

        if ($section === null || ! is_string($text) || $item->span_start === null || $item->span_end === null || $item->span_hash === null) {
            return false;
        }

        try {
            $section->verifiedText($text);
        } catch (SectionHashMismatch) {
            return false;
        }

        $span = mb_substr($text, $item->span_start, $item->span_end - $item->span_start, 'UTF-8');

        return hash_equals($item->span_hash, TextHash::of($span));
    }
}
