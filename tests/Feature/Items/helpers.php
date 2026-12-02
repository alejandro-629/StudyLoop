<?php

declare(strict_types=1);

use App\Actions\Materials\UploadMaterialVersion;
use App\Enums\MaterialFormat;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use Illuminate\Http\UploadedFile;

const ITEM_NOTES = "# Intro to HTTP caching\nCaches keep copies of responses.\n\n## Cache-Control\nThe no-store directive forbids storing the response.\n\n## Validators\nAn ETag lets a cache revalidate.";

/**
 * Uploads and parses (sync queue) a Markdown material for the course.
 */
function readyMaterial(User $uploader, Course $course, string $content = ITEM_NOTES, string $title = 'HTTP caching'): MaterialVersion
{
    $file = UploadedFile::fake()->createWithContent('notes.md', $content);

    $version = app(UploadMaterialVersion::class)->handle($uploader, $course, $file, MaterialFormat::Markdown, 'text/markdown', null, $title);

    return $version->refresh();
}

/**
 * A source reference for the first occurrence of $needle inside the
 * section with the given heading.
 *
 * @return array{section_id: int, start: int, end: int}
 */
function spanOf(MaterialVersion $version, string $heading, string $needle): array
{
    $section = SourceSection::query()->where('material_version_id', $version->id)->where('heading', $heading)->sole();
    $text = (string) $version->normalized_text;
    $offset = mb_strpos($text, $needle, $section->start, 'UTF-8');

    return ['section_id' => $section->id, 'start' => (int) $offset, 'end' => (int) $offset + mb_strlen($needle, 'UTF-8')];
}
