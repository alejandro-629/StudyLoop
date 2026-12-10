<?php

declare(strict_types=1);

use App\Enums\DraftRejectionReason;
use App\Enums\ItemType;
use App\Support\Drafts\DraftValidator;
use App\Support\Drafts\NearDuplicates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

/**
 * @return array{version: int, sections: list<array{id: string, course: string, heading: string, text: string, acceptable: list<array<string, mixed>>, unacceptable: list<array<string, mixed>>}>}
 */
function heldOutSections(): array
{
    /** @var array{version: int, sections: list<array{id: string, course: string, heading: string, text: string, acceptable: list<array<string, mixed>>, unacceptable: list<array<string, mixed>>}>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/fixtures/drafts/held-out-sections.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('describes 30 distinct sections across the four demo courses', function (): void {
    $sections = heldOutSections()['sections'];

    expect($sections)->toHaveCount(30)
        ->and(array_unique(array_column($sections, 'id')))->toHaveCount(30)
        ->and(array_unique(array_column($sections, 'heading')))->toHaveCount(30)
        ->and(array_values(array_unique(array_column($sections, 'course'))))->toBe(['BIO101', 'SPA201', 'NET110', 'SEC120']);

    $reasons = [];
    foreach ($sections as $section) {
        expect($section['acceptable'])->not->toBeEmpty();
        foreach ($section['unacceptable'] as $item) {
            $reasons[] = DraftRejectionReason::from($item['reason'])->value;
        }
    }

    // Every reviewer reason code has at least two labelled examples.
    foreach (DraftRejectionReason::cases() as $reason) {
        expect(array_count_values($reasons)[$reason->value] ?? 0)->toBeGreaterThanOrEqual(2);
    }
});

it('labels only items that pass every automatic rule, quoting each section exactly once', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $sections = heldOutSections()['sections'];
    $markdown = "# Held-out sections\n\n".implode("\n\n", array_map(fn (array $section): string => "## {$section['heading']}\n{$section['text']}", $sections))."\n";
    $version = readyMaterial($instructor, $course, $markdown, 'Held-out sections');
    $validator = app(DraftValidator::class);
    $acceptable = NearDuplicates::forCourse($course, (float) config('studyloop.ai.near_duplicate_threshold'));
    $types = ItemType::cases();

    foreach ($sections as $fixture) {
        $section = sectionNamed($version, $fixture['heading']);
        $text = $section->verifiedText((string) $version->normalized_text);
        expect($text)->toContain($fixture['text']);

        foreach ([...$fixture['acceptable'], ...$fixture['unacceptable']] as $index => $item) {
            $quote = (string) $item['quote'];
            $start = mb_strpos($text, $quote, 0, 'UTF-8');
            expect($start)->not->toBeFalse("{$fixture['id']} #{$index}: quote not in the section")
                ->and(mb_substr_count($text, $quote, 'UTF-8'))->toBe(1, "{$fixture['id']} #{$index}: quote is ambiguous");

            $isLabelledAcceptable = ! isset($item['reason']);
            $duplicates = $isLabelledAcceptable ? $acceptable : new NearDuplicates(1.0);
            $checked = $validator->check($course, $section, $text, $types, [...$item, 'quote_start' => $start], $duplicates);

            expect($checked->problems)->toBe([], "{$fixture['id']} #{$index}: ".json_encode($checked->problems));

            if ($isLabelledAcceptable) {
                $acceptable->add((string) $item['prompt'], $fixture['id']);
            }
        }
    }
});
