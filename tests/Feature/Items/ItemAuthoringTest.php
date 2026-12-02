<?php

declare(strict_types=1);

use App\Actions\Items\CreateItem;
use App\Actions\Items\ItemVersionConflict;
use App\Actions\Items\UpdateItem;
use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Course;
use App\Models\Item;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Materials\TextHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

/**
 * @param  array<string, mixed>  $input
 * @return array<string, list<string>>
 */
function itemErrors(Course $course, ItemType $type, array $input, ItemOrigin $origin = ItemOrigin::Manual): array
{
    try {
        app(CreateItem::class)->handle(User::factory()->create(), $course, $type, $input, $origin);
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

it('creates a multiple-choice item citing a hashed span', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $span = spanOf($version, 'Cache-Control', 'The no-store directive forbids storing the response.');

    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::MultipleChoice, [
        'prompt' => '  Which directive forbids storing a response?  ',
        'choices' => ['no-cache', 'no-store', 'private', 'max-age=0'],
        'correct_choice' => '1',
        'source' => $span,
    ]);

    $item->refresh();
    expect($item->prompt)->toBe('Which directive forbids storing a response?')
        ->and($item->choices)->toBe(['no-cache', 'no-store', 'private', 'max-age=0'])
        ->and($item->answer)->toBe(['correct_index' => 1])
        ->and($item->status)->toBe(ItemStatus::Draft)
        ->and($item->origin)->toBe(ItemOrigin::Manual)
        ->and($item->version)->toBe(1)
        ->and($item->span_start)->toBe($span['start'])
        ->and($item->span_hash)->toBe(TextHash::of('The no-store directive forbids storing the response.'));
});

it('creates cloze and short-answer items with their answer keys', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();

    $cloze = app(CreateItem::class)->handle($instructor, $course, ItemType::Cloze, [
        'prompt' => 'The {{ no-store }} directive forbids caching; an {{ ETag | entity tag }} enables revalidation.',
    ]);
    $short = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which header carries a validator?',
        'accepted_answers' => [' ETag ', 'Entity tag'],
    ]);

    expect($cloze->refresh()->answer)->toBe(['blanks' => [['no-store'], ['ETag', 'entity tag']]])
        ->and($cloze->choices)->toBeNull()
        ->and($short->refresh()->answer)->toBe(['accepted' => ['ETag', 'Entity tag']]);
});

it('rejects invalid multiple-choice answer keys', function (array $input, string $field): void {
    ['course' => $course] = cohortWithStaff();

    expect(itemErrors($course, ItemType::MultipleChoice, ['prompt' => 'Pick one', ...$input]))->toHaveKey($field);
})->with([
    'index past the end' => [['choices' => ['a', 'b'], 'correct_choice' => 2], 'correct_choice'],
    'negative index' => [['choices' => ['a', 'b'], 'correct_choice' => -1], 'correct_choice'],
    'missing key' => [['choices' => ['a', 'b']], 'correct_choice'],
    'one choice' => [['choices' => ['a'], 'correct_choice' => 0], 'choices'],
    'seven choices' => [['choices' => ['a', 'b', 'c', 'd', 'e', 'f', 'g'], 'correct_choice' => 0], 'choices'],
    'blank choice' => [['choices' => ['a', '  '], 'correct_choice' => 0], 'choices.1'],
    'duplicate after normalizing' => [['choices' => ['No-Store', 'no store'], 'correct_choice' => 0], 'choices.1'],
    'choices not a list' => [['choices' => ['x' => 'a', 'y' => 'b'], 'correct_choice' => 0], 'choices'],
    'accepted answers on MC' => [['choices' => ['a', 'b'], 'correct_choice' => 0, 'accepted_answers' => ['a']], 'accepted_answers'],
]);

it('rejects malformed cloze prompts', function (string $prompt): void {
    ['course' => $course] = cohortWithStaff();

    expect(itemErrors($course, ItemType::Cloze, ['prompt' => $prompt]))->toHaveKey('prompt');
})->with([
    'no gap' => ['Caches keep copies.'],
    'empty gap' => ['The {{  }} directive.'],
    'empty alternative' => ['The {{no-store|}} directive.'],
    'repeated alternative' => ['The {{no-store|No Store}} directive.'],
    'unclosed gap' => ['The {{no-store directive.'],
    'stray closing braces' => ['The no-store}} directive {{x}}.'],
    'six gaps' => ['{{a}} {{b}} {{c}} {{d}} {{e}} {{f}}'],
]);

it('refuses choices on a cloze item', function (): void {
    ['course' => $course] = cohortWithStaff();

    expect(itemErrors($course, ItemType::Cloze, ['prompt' => 'The {{x}}.', 'choices' => ['x', 'y']]))->toHaveKey('choices');
});

it('rejects short-answer keys that collide or say nothing', function (array $answers, string $field): void {
    ['course' => $course] = cohortWithStaff();

    expect(itemErrors($course, ItemType::ShortAnswer, ['prompt' => 'Name it', 'accepted_answers' => $answers]))->toHaveKey($field);
})->with([
    'none' => [[], 'accepted_answers'],
    'punctuation only' => [['?!'], 'accepted_answers.0'],
    'same without accents' => [['café', 'CAFE'], 'accepted_answers.1'],
    'eleven answers' => [range(1, 11), 'accepted_answers'],
]);

it('rejects spans outside the section, blank spans and other courses’ sections', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = SourceSection::query()->where('material_version_id', $version->id)->where('heading', 'Cache-Control')->sole();

    $otherCourse = Course::factory()->for($organization)->create();
    $foreign = readyMaterial($instructor, $otherCourse, "# Other\nForeign text here.", 'Other');
    $foreignSection = $foreign->sections()->firstOrFail();

    $base = ['prompt' => 'Name it', 'accepted_answers' => ['x']];

    expect(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => ['section_id' => $section->id, 'start' => $section->start, 'end' => $section->end + 1]]))->toHaveKey('source')
        ->and(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => ['section_id' => $section->id, 'start' => $section->start - 1, 'end' => $section->start + 3]]))->toHaveKey('source')
        ->and(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => ['section_id' => $section->id, 'start' => 40, 'end' => 40]]))->toHaveKey('source')
        ->and(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => ['section_id' => $foreignSection->id, 'start' => $foreignSection->start, 'end' => $foreignSection->end]]))->toHaveKey('source.section_id')
        ->and(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => ['section_id' => 999999, 'start' => 0, 'end' => 1]]))->toHaveKey('source.section_id');

    $newline = spanOf($version, 'Cache-Control', "\n");
    expect(itemErrors($course, ItemType::ShortAnswer, [...$base, 'source' => $newline]))->toHaveKey('source');
});

it('refuses a span whose section no longer matches its hash', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $span = spanOf($version, 'Cache-Control', 'no-store');
    SourceSection::query()->whereKey($span['section_id'])->update(['text_hash' => str_repeat('0', 64)]);

    expect(itemErrors($course, ItemType::ShortAnswer, ['prompt' => 'Name it', 'accepted_answers' => ['x'], 'source' => $span]))
        ->toHaveKey('source.section_id');
});

it('requires AI-drafted items to cite a source and holds them for review', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $input = ['prompt' => 'Which header carries a validator?', 'accepted_answers' => ['ETag']];

    expect(itemErrors($course, ItemType::ShortAnswer, $input, ItemOrigin::Ai))->toHaveKey('source');

    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, [...$input, 'source' => spanOf($version, 'Validators', 'An ETag lets a cache revalidate.')], ItemOrigin::Ai);
    expect($item->refresh()->status)->toBe(ItemStatus::InReview);
});

it('bumps the version on a real edit, ignores identical saves and refuses stale ones', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'Name it', 'accepted_answers' => ['ETag']]);

    $same = app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => ' Name it ', 'accepted_answers' => ['ETag']]);
    expect($same->version)->toBe(1);

    $edited = app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'Name the validator header', 'accepted_answers' => ['ETag']]);
    expect($edited->version)->toBe(2)->and($edited->prompt)->toBe('Name the validator header');

    expect(fn () => app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'Other tab', 'accepted_answers' => ['ETag']]))
        ->toThrow(ItemVersionConflict::class);
    expect($item->refresh()->prompt)->toBe('Name the validator header');
});

it('keeps the type fixed and validates edits with the item’s own rules', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::MultipleChoice, ['prompt' => 'Pick', 'choices' => ['a', 'b'], 'correct_choice' => 0]);

    expect(fn () => app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'Pick', 'choices' => ['a', 'b'], 'correct_choice' => 5]))
        ->toThrow(ValidationException::class);
    expect($item->refresh()->type)->toBe(ItemType::MultipleChoice)->and($item->version)->toBe(1);
});

it('does not let retired items be edited', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'Name it', 'accepted_answers' => ['ETag']]);
    Item::query()->whereKey($item->id)->update(['status' => ItemStatus::Retired->value]);

    expect(fn () => app(UpdateItem::class)->handle($instructor, $item, 1, ['prompt' => 'Changed', 'accepted_answers' => ['ETag']]))
        ->toThrow(ValidationException::class);
});

it('lets admins and instructors manage items, TAs only read them', function (): void {
    ['admin' => $admin, 'instructor' => $instructor, 'ta' => $ta, 'learner' => $learner, 'course' => $course] = cohortWithStaff();
    ['admin' => $otherAdmin] = cohortWithStaff();

    expect($admin->can('manageItems', $course))->toBeTrue()
        ->and($instructor->can('manageItems', $course))->toBeTrue()
        ->and($ta->can('manageItems', $course))->toBeFalse()
        ->and($ta->can('viewItems', $course))->toBeTrue()
        ->and($learner->can('viewItems', $course))->toBeFalse()
        ->and($otherAdmin->can('viewItems', $course))->toBeFalse();
});
