<?php

declare(strict_types=1);

use App\Models\MaterialVersion;
use App\Models\SourceSection;

require_once __DIR__.'/../Items/helpers.php';

function sectionNamed(MaterialVersion $version, string $heading): SourceSection
{
    return SourceSection::query()->where('material_version_id', $version->id)->where('heading', $heading)->sole();
}

/**
 * A well-formed proposal quoting $quote from the section, as the model
 * would send it (offsets relative to the section text).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function proposal(MaterialVersion $version, SourceSection $section, string $quote, array $overrides = []): array
{
    $sectionText = $section->verifiedText((string) $version->normalized_text);
    $start = mb_strpos($sectionText, $quote, 0, 'UTF-8');

    return [
        'type' => 'short_answer',
        'prompt' => 'Which directive forbids storing a response?',
        'choices' => [],
        'correct_choice' => null,
        'accepted_answers' => ['no-store'],
        'quote' => $quote,
        'quote_start' => $start === false ? 0 : $start,
        ...$overrides,
    ];
}
