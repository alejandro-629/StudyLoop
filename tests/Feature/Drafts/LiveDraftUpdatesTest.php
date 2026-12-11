<?php

declare(strict_types=1);

use App\Actions\Drafts\AcceptItemDraft;
use App\Actions\Drafts\RejectItemDraft;
use App\Actions\Drafts\RequestItemDrafts;
use App\Ai\Agents\ItemDraftAgent;
use App\Enums\DraftRejectionReason;
use App\Enums\DraftRunStatus;
use App\Enums\DraftStatus;
use App\Enums\ItemType;
use App\Events\DraftDecided;
use App\Events\DraftRunUpdated;
use App\Jobs\DraftItemsForSection;
use App\Livewire\Drafts\DraftWorkbench;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\User;
use App\Support\Drafts\DraftChannel;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

const LIVE_QUOTE = 'The no-store directive forbids storing the response.';

/**
 * Switch the test app to the Reverb broadcaster (no server needed: channel
 * authorization only signs the answer) and register the app's channels on it.
 */
function useReverb(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'app_id' => 'test-app',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ],
    ]);

    require base_path('routes/channels.php');
}

/**
 * @return TestResponse<Response>
 */
function authorizeDraftChannel(Course|int $course): TestResponse
{
    $id = $course instanceof Course ? $course->id : $course;

    return test()->post('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'presence-'.DraftChannel::name($id),
    ]);
}

/**
 * Pending drafts written through the faked SDK agent.
 *
 * @param  list<array<string, mixed>>  $overrides
 * @return list<AiItemDraft>
 */
function liveDrafts(User $instructor, Course $course, MaterialVersion $version, array $overrides = [[]]): array
{
    config(['studyloop.ai.provider' => 'hosted']);
    $section = sectionNamed($version, 'Cache-Control');
    $run = AiDraftRun::query()->create([
        'course_id' => $course->id,
        'source_section_id' => $section->id,
        'requested_by' => $instructor->id,
        'requested_types' => ['multiple_choice', 'cloze', 'short_answer'],
        'requested_count' => 10,
        'section_hash' => $section->text_hash,
        'status' => 'queued',
        'provider' => 'hosted',
        'prompt_version' => 'item-drafts.v1',
        'prompt_sha256' => str_repeat('a', 64),
    ]);

    ItemDraftAgent::fake([['items' => array_map(fn (array $override): array => proposal($version, $section, LIVE_QUOTE, $override), $overrides)]]);
    app()->call([new DraftItemsForSection($run->id), 'handle']);

    return AiItemDraft::query()->where('run_id', $run->id)->orderBy('position')->get()->all();
}

it('admits course staff to the draft channel with what co-reviewers may see', function (string $who, bool $canDecide): void {
    useReverb();
    $staff = cohortWithStaff();

    $this->actingAs($staff[$who]);
    $response = authorizeDraftChannel($staff['course'])->assertOk();

    $member = json_decode((string) $response->json('channel_data'), true);
    expect($response->json('auth'))->toStartWith('test-key:')
        ->and($member['user_id'])->toBe((string) $staff[$who]->id)
        ->and($member['user_info'])->toBe(['id' => $staff[$who]->id, 'name' => $staff[$who]->name, 'canDecide' => $canDecide]);
})->with([
    'org admin' => ['admin', true],
    'instructor' => ['instructor', true],
    'TA (read only)' => ['ta', false],
]);

it('refuses learners, other organizations and unknown courses', function (): void {
    useReverb();
    $staff = cohortWithStaff();
    $other = cohortWithStaff();

    $this->actingAs($staff['learner']);
    authorizeDraftChannel($staff['course'])->assertForbidden();

    // An instructor of another organization's course, and an admin of it.
    $this->actingAs($other['instructor']);
    authorizeDraftChannel($staff['course'])->assertForbidden();
    $this->actingAs($other['admin']);
    authorizeDraftChannel($staff['course'])->assertForbidden();

    $this->actingAs($staff['instructor']);
    authorizeDraftChannel(999_999)->assertForbidden();

    // A learner in one cohort who teaches another cohort of the same course is staff there.
    $second = Cohort::factory()->for($staff['course'])->create();
    $second->members()->attach($staff['learner'], ['role' => 'ta']);
    $this->actingAs($staff['learner']);
    authorizeDraftChannel($staff['course'])->assertOk();
});

it('refuses guests', function (): void {
    useReverb();
    $staff = cohortWithStaff();

    authorizeDraftChannel($staff['course'])->assertForbidden();
});

it('announces run progress on the course channel without any draft text', function (): void {
    Event::fake([DraftRunUpdated::class, DraftDecided::class]);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);

    [$draft] = liveDrafts($instructor, $course, $version);

    $events = Event::dispatched(DraftRunUpdated::class)->map(fn (array $call): DraftRunUpdated => $call[0])->values();
    expect($events->map(fn (DraftRunUpdated $event): string => $event->status)->all())->toBe(['running', 'completed']);

    $completed = $events->last();
    expect($completed->broadcastOn()->name)->toBe('presence-course.'.$course->id.'.drafts')
        ->and($completed->broadcastAs())->toBe('draft.run-updated')
        ->and($completed->broadcastWith())->toBe([
            'runId' => $draft->run_id,
            'status' => 'completed',
            'failureReason' => null,
            'validCount' => 1,
            'invalidCount' => 0,
        ]);

    $payload = json_encode($events->map(fn (DraftRunUpdated $event): array => $event->broadcastWith())->all(), JSON_THROW_ON_ERROR);
    expect($payload)->not->toContain('no-store')->not->toContain('Which directive');
});

it('announces queued and failed runs', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $section = sectionNamed($version, 'Cache-Control');
    Event::fake([DraftRunUpdated::class]);
    Queue::fake();

    $run = app(RequestItemDrafts::class)->handle($instructor, $course, $section->id, [ItemType::ShortAnswer], 2);

    // Drafting is switched off before the worker picks the run up.
    config(['studyloop.ai.monthly_token_budget' => 0]);
    app()->call([new DraftItemsForSection($run->id), 'handle']);

    $statuses = Event::dispatched(DraftRunUpdated::class)
        ->map(fn (array $call): array => [$call[0]->runId, $call[0]->status, $call[0]->failureReason])
        ->values()->all();

    expect($statuses)->toBe([
        [$run->id, 'queued', null],
        [$run->id, 'running', null],
        [$run->id, 'failed', 'budget_exhausted'],
    ]);
});

it('announces accepted and rejected drafts with who decided', function (): void {
    ['instructor' => $instructor, 'admin' => $admin, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$first, $second] = liveDrafts($instructor, $course, $version, [[], ['prompt' => 'What does no-store forbid caches to do?']]);
    Event::fake([DraftDecided::class]);

    app(AcceptItemDraft::class)->handle($instructor, $first);
    app(RejectItemDraft::class)->handle($admin, $second, DraftRejectionReason::Trivial, 'too easy');

    $events = Event::dispatched(DraftDecided::class)->map(fn (array $call): array => $call[0]->broadcastWith())->values()->all();
    expect($events)->toBe([
        ['draftId' => $first->id, 'status' => 'accepted', 'decidedBy' => $instructor->id],
        ['draftId' => $second->id, 'status' => 'rejected', 'decidedBy' => $admin->id],
    ]);
    // The note is course content and is not broadcast.
    expect(json_encode($events, JSON_THROW_ON_ERROR))->not->toContain('too easy');
});

it('keeps drafting and deciding working when the broadcaster fails', function (): void {
    Broadcast::extend('broken', fn (): Broadcaster => new class extends Broadcaster
    {
        public function auth($request): mixed
        {
            return null;
        }

        public function validAuthenticationResponse($request, $result): mixed
        {
            return null;
        }

        /**
         * @param  array<int, mixed>  $channels
         * @param  array<string, mixed>  $payload
         */
        public function broadcast(array $channels, $event, array $payload = []): void
        {
            throw new RuntimeException('Reverb is down');
        }
    });
    config(['broadcasting.default' => 'broken', 'broadcasting.connections.broken' => ['driver' => 'broken']]);
    app(BroadcastManager::class)->purge('broken');
    Log::spy();

    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = liveDrafts($instructor, $course, $version);

    expect(AiDraftRun::query()->findOrFail($draft->run_id)->status)->toBe(DraftRunStatus::Completed);
    app(AcceptItemDraft::class)->handle($instructor, $draft);
    expect($draft->refresh()->status)->toBe(DraftStatus::Accepted);

    Log::shouldHaveReceived('warning')->with('realtime.broadcast_failed', ['event' => DraftRunUpdated::class, 'exception' => RuntimeException::class]);
    Log::shouldHaveReceived('warning')->with('realtime.broadcast_failed', ['event' => DraftDecided::class, 'exception' => RuntimeException::class]);
});

it('tells a reviewer when someone else decided the draft they have open', function (): void {
    ['instructor' => $instructor, 'admin' => $admin, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$first, $second] = liveDrafts($instructor, $course, $version, [[], ['prompt' => 'What does no-store forbid caches to do?']]);

    $component = Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->assertSet('selectedId', $first->id)
        ->assertSeeHtml('course.'.$course->id.'.drafts');

    // Still pending: nothing changes.
    $component->call('draftDecided', $first->id)->assertSet('notice', null)->assertSet('selectedId', $first->id);

    app(RejectItemDraft::class)->handle($admin, $first, DraftRejectionReason::Ambiguous);

    $component->call('draftDecided', $first->id)
        ->assertSet('selectedId', $second->id)
        ->assertSee('Another reviewer just decided the draft you were looking at.');
});

it('stays quiet about own decisions, other drafts and other courses', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$first, $second] = liveDrafts($instructor, $course, $version, [[], ['prompt' => 'What does no-store forbid caches to do?']]);

    $other = cohortWithStaff();
    $otherVersion = readyMaterial($other['instructor'], $other['course']);
    [$foreign] = liveDrafts($other['instructor'], $other['course'], $otherVersion);
    app(RejectItemDraft::class)->handle($other['instructor'], $foreign, DraftRejectionReason::Trivial);

    $component = Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->set('selectedId', $second->id);

    app(RejectItemDraft::class)->handle($instructor, $second, DraftRejectionReason::Trivial);
    app(RejectItemDraft::class)->handle($instructor, $first, DraftRejectionReason::Trivial);

    $component->call('draftDecided', $second->id)->assertSet('notice', null)
        ->call('draftDecided', $first->id)->assertSet('notice', null)
        ->call('draftDecided', $foreign->id)->assertSet('notice', null);
});
