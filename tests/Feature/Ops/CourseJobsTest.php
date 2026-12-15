<?php

declare(strict_types=1);

use App\Enums\DraftFailureReason;
use App\Enums\MaterialFailureReason;
use App\Enums\MaterialStatus;
use App\Enums\OrganizationRole;
use App\Livewire\Jobs\CourseJobs;
use App\Models\AiDraftRun;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/../Items/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

/**
 * @param  array<string, mixed>  $attributes
 */
function draftRun(Course $course, MaterialVersion $version, array $attributes = []): AiDraftRun
{
    $section = $version->sections()->orderBy('position')->firstOrFail();

    return AiDraftRun::query()->create([
        'course_id' => $course->id,
        'source_section_id' => $section->id,
        'requested_types' => ['short_answer'],
        'requested_count' => 3,
        'section_hash' => $section->text_hash,
        'status' => 'queued',
        'provider' => 'mock',
        'prompt_version' => 'item-drafts.v1',
        'prompt_sha256' => str_repeat('a', 64),
        ...$attributes,
    ]);
}

it('opens the job status page for staff who may read the material', function (string $who, int $status): void {
    $staff = cohortWithStaff();

    if ($who === 'outsider') {
        $user = User::factory()->create();
        Organization::factory()->create()->members()->attach($user, ['role' => OrganizationRole::Admin->value]);
    } else {
        $user = $staff[$who];
    }

    $this->actingAs($user)->get(route('jobs.index', $staff['course']))->assertStatus($status);
})->with([
    'org admin' => ['admin', 200],
    'instructor' => ['instructor', 200],
    'teaching assistant' => ['ta', 200],
    'learner' => ['learner', 403],
    'admin of another organization' => ['outsider', 403],
]);

it('sends guests to sign in', function (): void {
    ['course' => $course] = cohortWithStaff();

    $this->get(route('jobs.index', $course))->assertRedirect(route('login'));
});

it('lists parsing and drafting jobs with their states and failure reasons', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $ready = readyMaterial($instructor, $course);
    $broken = readyMaterial($instructor, $course, "# Other\nNotes.", 'Broken notes');
    $broken->forceFill(['status' => MaterialStatus::Failed, 'failure_reason' => MaterialFailureReason::NoText])->save();
    draftRun($course, $ready, ['status' => 'completed', 'attempts' => 1, 'valid_count' => 2, 'invalid_count' => 1, 'finished_at' => now()]);
    draftRun($course, $ready, ['status' => 'failed', 'attempts' => 3, 'failure_reason' => DraftFailureReason::ModelUnavailable, 'finished_at' => now()]);

    Livewire::actingAs($instructor)
        ->test(CourseJobs::class, ['course' => $course])
        ->assertSee('HTTP caching, version 1')
        ->assertSee('Broken notes, version 1')
        ->assertSee(MaterialFailureReason::NoText->label())
        ->assertSee('2 valid, 1 invalid')
        ->assertSee(DraftFailureReason::ModelUnavailable->label())
        ->assertSeeHtml('data-state="failed"')
        ->assertDontSeeHtml('wire:poll')
        ->assertViewHas('counts', ['waiting' => 0, 'running' => 0, 'failed' => 2, 'stale' => 0]);
});

it('polls while a job is active and flags jobs that wait too long', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $run = draftRun($course, $version);
    $this->travel(11)->minutes();

    $component = Livewire::actingAs($instructor)->test(CourseJobs::class, ['course' => $course])
        ->assertSeeHtml('wire:poll.5s')
        ->assertSee('Taking longer than expected.')
        ->assertViewHas('counts', ['waiting' => 1, 'running' => 0, 'failed' => 0, 'stale' => 1]);

    $run->forceFill(['status' => 'running', 'attempts' => 1])->save();
    $this->travelBack();

    $component->call('$refresh')
        ->assertDontSee('Taking longer than expected.')
        ->assertViewHas('counts', ['waiting' => 0, 'running' => 1, 'failed' => 0, 'stale' => 0]);
});

it('never shows material text or draft content', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    draftRun($course, $version, ['status' => 'completed', 'finished_at' => now()]);

    Livewire::actingAs($instructor)->test(CourseJobs::class, ['course' => $course])
        ->assertDontSee('no-store directive forbids')
        ->assertDontSee('Caches keep copies');
});

it('only lists jobs of the course in the URL', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $other = Course::factory()->for($organization)->create();
    readyMaterial($instructor, $other, "# Elsewhere\nOther course.", 'Other course notes');

    Livewire::actingAs($instructor)->test(CourseJobs::class, ['course' => $course])
        ->assertDontSee('Other course notes')
        ->assertSee('No material uploaded yet.');
});

it('stops answering when the role is removed while the page is open', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();

    $component = Livewire::actingAs($instructor)->test(CourseJobs::class, ['course' => $course])->assertOk();
    $cohort->members()->detach($instructor);

    $component->call('$refresh')->assertForbidden();
});
