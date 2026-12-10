<?php

declare(strict_types=1);

use App\Actions\Drafts\RequestItemDrafts;
use App\Actions\Items\CreateItem;
use App\Ai\Agents\ItemDraftAgent;
use App\Ai\ItemDrafts\DraftPrompt;
use App\Ai\ItemDrafts\MockDraftWriter;
use App\Enums\DraftFailureReason;
use App\Enums\DraftRunStatus;
use App\Enums\DraftStatus;
use App\Enums\ItemType;
use App\Jobs\DraftItemsForSection;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\Item;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Materials\TextHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Prompts\AgentPrompt;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config(['studyloop.ai.provider' => 'hosted']);
});

function runJob(AiDraftRun $run): void
{
    app()->call([new DraftItemsForSection($run->id), 'handle']);
}

/**
 * @param  list<ItemType>  $types
 */
function queuedRun(User $instructor, Course $course, SourceSection $section, array $types = [ItemType::MultipleChoice, ItemType::Cloze, ItemType::ShortAnswer], int $count = 10): AiDraftRun
{
    Queue::fake();

    return app(RequestItemDrafts::class)->handle($instructor, $course, $section->id, $types, $count);
}

it('drafts grounded items with the mock provider and creates no items', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');

    $run = app(RequestItemDrafts::class)->handle($instructor, $course, $section->id, [ItemType::Cloze, ItemType::ShortAnswer], 3);

    $run->refresh();
    expect($run->status)->toBe(DraftRunStatus::Completed)
        ->and($run->model)->toBe(MockDraftWriter::MODEL)
        ->and($run->prompt_version)->toBe('item-drafts.v1')
        ->and($run->prompt_sha256)->toBe(DraftPrompt::current()->sha256)
        ->and($run->valid_count)->toBeGreaterThan(0)
        ->and(Item::query()->count())->toBe(0);

    $text = (string) $version->normalized_text;
    foreach (AiItemDraft::query()->get() as $draft) {
        expect($draft->status)->toBe(DraftStatus::Pending)
            ->and($draft->span_start)->toBeGreaterThanOrEqual($section->start)
            ->and($draft->span_end)->toBeLessThanOrEqual($section->end)
            ->and($draft->span_hash)->toBe(TextHash::of(mb_substr($text, (int) $draft->span_start, (int) $draft->span_end - (int) $draft->span_start)));
    }
});

it('sends only the section and stores each proposal with the rules it broke', function (): void {
    ['instructor' => $instructor, 'learner' => $learner, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    $quote = 'The no-store directive forbids storing the response.';
    app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, ['prompt' => 'Which header carries a validator?', 'accepted_answers' => ['ETag']]);

    $run = queuedRun($instructor, $course, $section, [ItemType::MultipleChoice, ItemType::ShortAnswer], 9);

    ItemDraftAgent::fake([['items' => [
        proposal($version, $section, $quote),
        proposal($version, $section, $quote, ['type' => 'multiple_choice', 'prompt' => 'What does no-store forbid?', 'choices' => ['Storing', 'Revalidating'], 'correct_choice' => 0, 'accepted_answers' => []]),
        proposal($version, $section, $quote, ['type' => 'multiple_choice', 'prompt' => 'Pick the directive', 'choices' => ['no-store', 'max-age'], 'correct_choice' => 2, 'accepted_answers' => []]),
        proposal($version, $section, $quote, ['type' => 'multiple_choice', 'prompt' => 'Pick one directive', 'choices' => ['no-store', 'No store!'], 'correct_choice' => 0, 'accepted_answers' => []]),
        proposal($version, $section, $quote, ['prompt' => 'Name the directive in this passage', 'quote_start' => 500]),
        proposal($version, $section, $quote, ['prompt' => 'Name the forbidding directive', 'quote' => 'The no-store directive allows storing.']),
        proposal($version, $section, $quote, ['prompt' => 'Which header carries a validator']),
        proposal($version, $section, $quote, ['type' => 'cloze', 'prompt' => 'The {{no-store}} directive forbids storing.', 'accepted_answers' => []]),
        ['type' => 'short_answer', 'prompt' => 'Missing fields'],
        proposal($version, $section, $quote, ['prompt' => 'One too many']),
    ]]]);

    runJob($run);

    ItemDraftAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, $quote)
        && ! str_contains($prompt->prompt, $learner->email)
        && ! str_contains($prompt->prompt, 'Validators'));

    $drafts = AiItemDraft::query()->orderBy('position')->get();
    expect($drafts->map(fn (AiItemDraft $draft): array => [$draft->status->value, array_map(fn ($problem) => $problem->value, $draft->problemCodes())])->all())->toBe([
        ['pending', []],
        ['pending', []],
        ['invalid', ['answer_key']],
        ['invalid', ['choices']],
        ['invalid', ['span_out_of_range']],
        ['invalid', ['span_mismatch']],
        ['invalid', ['near_duplicate']],
        ['invalid', ['type_not_requested']],
        ['invalid', ['malformed']],
        ['invalid', ['too_many']],
    ]);

    $run->refresh();
    expect($run->status)->toBe(DraftRunStatus::Completed)
        ->and([$run->valid_count, $run->invalid_count])->toBe([2, 8])
        ->and(Item::query()->count())->toBe(1);
});

it('refuses a near-duplicate of a draft written earlier in the same run', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    $quote = 'The no-store directive forbids storing the response.';
    $run = queuedRun($instructor, $course, $section);

    ItemDraftAgent::fake([['items' => [
        proposal($version, $section, $quote),
        proposal($version, $section, $quote, ['prompt' => 'Which directive forbids storing a response, exactly?']),
    ]]]);
    runJob($run);

    expect(AiItemDraft::query()->orderBy('position')->pluck('status')->map->value->all())->toBe(['pending', 'invalid']);
});

it('keeps nothing when the answer has no list of items', function (mixed $answer): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $section = sectionNamed(readyMaterial($instructor, $course), 'Cache-Control');
    $run = queuedRun($instructor, $course, $section);

    ItemDraftAgent::fake([$answer]);
    runJob($run);

    expect($run->refresh()->status)->toBe(DraftRunStatus::Failed)
        ->and($run->failure_reason)->toBe(DraftFailureReason::InvalidOutput)
        ->and(AiItemDraft::query()->count())->toBe(0);
})->with([
    'other keys' => [['questions' => []]],
    'items not a list' => [['items' => ['a' => 1]]],
    'plain text' => ['Here are some questions!'],
]);

it('marks the run failed after the provider stays down and stores nothing', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $section = sectionNamed(readyMaterial($instructor, $course), 'Cache-Control');
    $run = queuedRun($instructor, $course, $section);

    ItemDraftAgent::fake(fn () => throw new RuntimeException('connection refused'));

    expect(fn () => runJob($run))->toThrow(RuntimeException::class);
    expect($run->refresh()->status)->toBe(DraftRunStatus::Running)->and($run->attempts)->toBe(1);

    (new DraftItemsForSection($run->id))->failed(new RuntimeException('connection refused'));

    expect($run->refresh()->status)->toBe(DraftRunStatus::Failed)
        ->and($run->failure_reason)->toBe(DraftFailureReason::ModelUnavailable)
        ->and(AiItemDraft::query()->count())->toBe(0);
});

it('stores drafts once when the job runs again', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    $run = queuedRun($instructor, $course, $section);

    ItemDraftAgent::fake([['items' => [proposal($version, $section, 'The no-store directive forbids storing the response.')]]]);
    runJob($run);
    runJob($run);

    expect(AiItemDraft::query()->count())->toBe(1);
    ItemDraftAgent::assertPromptedTimes(1);
});

it('does not send a section whose text no longer matches its hash', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $section = sectionNamed(readyMaterial($instructor, $course), 'Cache-Control');
    $run = queuedRun($instructor, $course, $section);
    SourceSection::query()->whereKey($section->id)->update(['text_hash' => str_repeat('0', 64)]);

    ItemDraftAgent::fake();
    runJob($run);

    expect($run->refresh()->failure_reason)->toBe(DraftFailureReason::SectionChanged);
    ItemDraftAgent::assertNeverPrompted();
});

it('queues one run per section while one is active and checks the request', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $section = sectionNamed(readyMaterial($instructor, $course), 'Cache-Control');
    Queue::fake();
    $request = app(RequestItemDrafts::class);

    $first = $request->handle($instructor, $course, $section->id, [ItemType::Cloze], 3);
    $second = $request->handle($instructor, $course, $section->id, [ItemType::ShortAnswer], 5);

    expect($second->id)->toBe($first->id)->and(AiDraftRun::query()->count())->toBe(1);
    Queue::assertPushed(DraftItemsForSection::class, 1);

    $other = Course::factory()->for($organization)->create();
    expect(fn () => $request->handle($instructor, $other, $section->id, [ItemType::Cloze], 3))->toThrow(ValidationException::class)
        ->and(fn () => $request->handle($instructor, $course, $section->id, [], 3))->toThrow(ValidationException::class)
        ->and(fn () => $request->handle($instructor, $course, $section->id, [ItemType::Cloze], 11))->toThrow(ValidationException::class)
        ->and(fn () => $request->handle($instructor, $course, $section->id, [ItemType::Cloze], 0))->toThrow(ValidationException::class);
});
