<?php

declare(strict_types=1);

use App\Actions\Drafts\RequestItemDrafts;
use App\Ai\Agents\ItemDraftAgent;
use App\Ai\ItemDrafts\DraftPrompt;
use App\Ai\ItemDrafts\ItemDrafter;
use App\Ai\ItemDrafts\MockDraftWriter;
use App\Enums\AiCallOutcome;
use App\Enums\DraftFailureReason;
use App\Enums\DraftRunStatus;
use App\Enums\ItemType;
use App\Jobs\DraftItemsForSection;
use App\Livewire\Drafts\DraftWorkbench;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\AiUsageRecord;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\Organization;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Ai\TokenBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

const USAGE_QUOTE = 'The no-store directive forbids storing the response.';

beforeEach(function (): void {
    Storage::fake('local');
    config(['studyloop.ai.monthly_token_budget' => 10_000]);
});

/**
 * A queued run for the Cache-Control section, without running its job.
 *
 * @return array{run: AiDraftRun, version: MaterialVersion, section: SourceSection}
 */
function usageRun(User $instructor, Course $course): array
{
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    Queue::fake();
    $run = app(RequestItemDrafts::class)->handle($instructor, $course, $section->id, [ItemType::ShortAnswer], 3);

    return ['run' => $run, 'version' => $version, 'section' => $section];
}

function usageJob(AiDraftRun $run): void
{
    app()->call([new DraftItemsForSection($run->id), 'handle']);
}

function spend(Organization $organization, int $tokens, ?string $at = null): void
{
    $record = new AiUsageRecord([
        'organization_id' => $organization->id,
        'purpose' => AiUsageRecord::PURPOSE_ITEM_DRAFTS,
        'attempt' => 1,
        'provider' => 'hosted',
        'prompt_version' => 'item-drafts.v1',
        'prompt_sha256' => str_repeat('b', 64),
        'outcome' => AiCallOutcome::Answered,
        'input_tokens' => $tokens,
        'output_tokens' => 0,
        'latency_ms' => 10,
    ]);
    if ($at !== null) {
        $record->created_at = Carbon::parse($at, 'UTC');
    }
    $record->save();
}

it('records estimated usage, latency and the prompt for a mock call', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['organization' => $organization, 'instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run] = usageRun($instructor, $course);

    usageJob($run);

    $record = AiUsageRecord::query()->sole();
    expect($record->organization_id)->toBe($organization->id)
        ->and($record->course_id)->toBe($course->id)
        ->and($record->run_id)->toBe($run->id)
        ->and($record->attempt)->toBe(1)
        ->and([$record->provider, $record->sdk_provider, $record->model])->toBe(['mock', null, MockDraftWriter::MODEL])
        ->and([$record->prompt_version, $record->prompt_sha256])->toBe(['item-drafts.v1', DraftPrompt::current()->sha256])
        ->and($record->outcome)->toBe(AiCallOutcome::Answered)
        ->and($record->tokens_estimated)->toBeTrue()
        ->and($record->input_tokens)->toBeGreaterThan(0)
        ->and($record->output_tokens)->toBeGreaterThan(0)
        ->and($record->latency_ms)->toBeGreaterThanOrEqual(0)
        ->and(app(TokenBudget::class)->usedThisMonth($organization->id))->toBe($record->totalTokens());
});

it('records the tokens and model the hosted provider reports', function (): void {
    config(['studyloop.ai.provider' => 'hosted', 'studyloop.ai.providers.hosted.sdk_provider' => 'openai']);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run, 'version' => $version, 'section' => $section] = usageRun($instructor, $course);
    $items = ['items' => [proposal($version, $section, USAGE_QUOTE)]];

    ItemDraftAgent::fake([new StructuredTextResponse($items, (string) json_encode($items), new TextUsage(1200, 340), new Meta('openai', 'gpt-test-1'))]);
    usageJob($run);

    $record = AiUsageRecord::query()->sole();
    expect([$record->provider, $record->sdk_provider, $record->model])->toBe(['hosted', 'openai', 'gpt-test-1'])
        ->and([$record->input_tokens, $record->output_tokens, $record->tokens_estimated])->toBe([1200, 340, false])
        ->and($run->refresh()->status)->toBe(DraftRunStatus::Completed);
});

it('sends local runs to the configured local SDK provider, model and timeout', function (): void {
    config([
        'studyloop.ai.provider' => 'local',
        'studyloop.ai.providers.local' => ['sdk_provider' => 'ollama', 'model' => 'llama3.2', 'timeout_seconds' => 240],
    ]);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run, 'version' => $version, 'section' => $section] = usageRun($instructor, $course);
    expect($run->provider)->toBe('local');

    ItemDraftAgent::fake([['items' => [proposal($version, $section, USAGE_QUOTE)]]]);
    usageJob($run);

    ItemDraftAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->provider->name() === 'ollama'
        && $prompt->model === 'llama3.2'
        && $prompt->timeout === 240);
    $record = AiUsageRecord::query()->sole();
    expect([$record->provider, $record->sdk_provider, $record->model])->toBe(['local', 'ollama', 'llama3.2'])
        ->and(AiItemDraft::query()->where('run_id', $run->id)->count())->toBe(1);
});

it('refuses provider settings without an SDK provider', function (): void {
    config(['studyloop.ai.providers.local.sdk_provider' => '']);

    expect(fn () => ItemDrafter::settings('local'))->toThrow(RuntimeException::class)
        ->and(fn () => ItemDrafter::settings('mock'))->toThrow(RuntimeException::class);
});

it('records failed and malformed calls too, without their messages', function (): void {
    config(['studyloop.ai.provider' => 'hosted']);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run] = usageRun($instructor, $course);
    $calls = 0;

    ItemDraftAgent::fake(function () use (&$calls): array {
        if ($calls++ === 0) {
            throw new RuntimeException('provider echoed: secret section text');
        }

        return ['answer' => 'no items here'];
    });

    expect(fn () => usageJob($run))->toThrow(RuntimeException::class);
    usageJob($run);

    $records = AiUsageRecord::query()->orderBy('id')->get();
    expect($records->map(fn (AiUsageRecord $record): array => [$record->attempt, $record->outcome, $record->error_class])->all())->toBe([
        [1, AiCallOutcome::Error, RuntimeException::class],
        [2, AiCallOutcome::InvalidOutput, null],
    ])
        ->and($records[0]->totalTokens())->toBe(0)
        ->and(json_encode($records->toArray()))->not->toContain('secret section text')
        ->and($run->refresh()->failure_reason)->toBe(DraftFailureReason::InvalidOutput);
});

it('refuses new requests once the organization has spent its monthly budget', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['organization' => $organization, 'instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    spend($organization, 10_000);

    try {
        app(RequestItemDrafts::class)->handle($instructor, $course, $section->id, [ItemType::Cloze], 2);
        $this->fail('Expected the budget to refuse the request.');
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe(['budget']);
    }

    expect(AiDraftRun::query()->count())->toBe(0);
});

it('fails a queued run without calling the model when the budget ran out meanwhile', function (): void {
    config(['studyloop.ai.provider' => 'hosted']);
    ['organization' => $organization, 'instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run] = usageRun($instructor, $course);
    ItemDraftAgent::fake();

    spend($organization, 10_001);
    usageJob($run);

    ItemDraftAgent::assertNeverPrompted();
    $run->refresh();
    expect($run->status)->toBe(DraftRunStatus::Failed)
        ->and($run->failure_reason)->toBe(DraftFailureReason::BudgetExhausted)
        ->and(AiUsageRecord::query()->where('run_id', $run->id)->count())->toBe(0);
});

it('counts only this calendar month (UTC) and only the same organization', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
    ['organization' => $organization, 'instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $other = cohortWithStaff();

    spend($organization, 9_000, '2026-11-30 23:59:59');
    spend($other['organization'], 10_000);
    spend($organization, 2_500);

    $budget = app(TokenBudget::class);
    expect($budget->usedThisMonth($organization->id))->toBe(2_500)
        ->and($budget->remaining($organization->id))->toBe(7_500)
        ->and($budget->exhausted($other['organization']->id))->toBeTrue()
        ->and($budget->period()[1]->toDateString())->toBe('2027-01-01');

    ['run' => $run] = usageRun($instructor, $course);
    expect($run->status)->toBe(DraftRunStatus::Queued);
});

it('turns drafting off with a zero budget while manual authoring stays available', function (): void {
    config(['studyloop.ai.provider' => 'mock', 'studyloop.ai.monthly_token_budget' => 0]);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    readyMaterial($instructor, $course);

    $this->actingAs($instructor)->get(route('items.create', $course))->assertOk();
    expect(app(TokenBudget::class)->exhausted($course->organization_id))->toBeTrue();
});

it('shows the budget and each run’s tokens in the workbench and explains a refusal', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['organization' => $organization, 'instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    ['run' => $run] = usageRun($instructor, $course);
    usageJob($run);
    $used = AiUsageRecord::query()->sole()->totalTokens();
    $section = $run->sourceSection;

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->assertSee('AI tokens used this month: '.number_format($used).' of 10,000')
        ->assertSee($used.' tokens');

    spend($organization, 10_000);

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->set('section_id', (string) $section?->id)
        ->set('types', ['cloze'])
        ->set('count', 2)
        ->call('requestDrafts')
        ->assertHasErrors(['budget'])
        ->assertSee('used its AI token budget for the month');
});

it('keeps usage records append-only', function (): void {
    ['organization' => $organization] = cohortWithStaff();
    spend($organization, 10);

    $record = AiUsageRecord::query()->sole();
    $record->input_tokens = 0;

    expect(fn () => $record->save())->toThrow(LogicException::class)
        ->and($record->refresh()->input_tokens)->toBe(10);
});
