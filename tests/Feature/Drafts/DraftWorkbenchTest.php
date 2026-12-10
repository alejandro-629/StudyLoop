<?php

declare(strict_types=1);

use App\Actions\Decks\CreateDeck;
use App\Actions\Decks\DeckNotPublishable;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Actions\Drafts\AcceptItemDraft;
use App\Actions\Drafts\DraftAlreadyDecided;
use App\Actions\Drafts\RejectItemDraft;
use App\Actions\Items\CreateItem;
use App\Ai\Agents\ItemDraftAgent;
use App\Enums\DraftRejectionReason;
use App\Enums\DraftStatus;
use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Jobs\DraftItemsForSection;
use App\Livewire\Drafts\DraftWorkbench;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\Item;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake('local'));

const NO_STORE = 'The no-store directive forbids storing the response.';

/**
 * Pending drafts for the Cache-Control section, written through the faked
 * SDK agent.
 *
 * @param  list<array<string, mixed>>  $overrides  one proposal per entry
 * @return list<AiItemDraft>
 */
function pendingDrafts(User $instructor, Course $course, MaterialVersion $version, array $overrides = [[]]): array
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

    ItemDraftAgent::fake([['items' => array_map(fn (array $override): array => proposal($version, $section, NO_STORE, $override), $overrides)]]);
    app()->call([new DraftItemsForSection($run->id), 'handle']);

    return AiItemDraft::query()->where('run_id', $run->id)->orderBy('position')->get()->all();
}

it('accepts a draft as proposed into a draft item citing the same span', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version);

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->assertSet('selectedId', $draft->id)
        ->assertSee('no-store directive forbids storing')
        ->call('accept')
        ->assertHasNoErrors();

    $item = Item::query()->sole();
    $draft->refresh();
    expect($item->status)->toBe(ItemStatus::Draft)
        ->and($item->origin)->toBe(ItemOrigin::Ai)
        ->and($item->answer)->toBe(['accepted' => ['no-store']])
        ->and([$item->source_section_id, $item->span_start, $item->span_end, $item->span_hash])
        ->toBe([$draft->source_section_id, $draft->span_start, $draft->span_end, $draft->span_hash])
        ->and($draft->status)->toBe(DraftStatus::Accepted)
        ->and($draft->item_id)->toBe($item->id)
        ->and($draft->edited)->toBeFalse()
        ->and($draft->decided_by)->toBe($instructor->id);
});

it('records edits made before accepting and refuses invalid ones', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version, [[
        'type' => 'multiple_choice', 'prompt' => 'What does no-store forbid?', 'choices' => ['Storing', 'Revalidating'], 'correct_choice' => 0, 'accepted_answers' => [],
    ]]);

    $component = Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->set('choices.1', 'storing ')
        ->call('accept')
        ->assertHasErrors('choices.1');

    expect(Item::query()->count())->toBe(0)->and($draft->refresh()->status)->toBe(DraftStatus::Pending);

    $component->set('choices.1', 'Revalidating the response')
        ->set('correct_choice', '0')
        ->call('accept')
        ->assertHasNoErrors();

    expect(Item::query()->sole()->choices)->toBe(['Storing', 'Revalidating the response'])
        ->and($draft->refresh()->edited)->toBeTrue();
});

it('rejects a draft only with a reason code', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version);

    $component = Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->call('reject')
        ->assertHasErrors('reason');

    expect($draft->refresh()->status)->toBe(DraftStatus::Pending);

    $component->set('reason', 'trivial')->set('note', '  Too easy.  ')->call('reject')->assertHasNoErrors();

    $draft->refresh();
    expect($draft->status)->toBe(DraftStatus::Rejected)
        ->and($draft->reason_code)->toBe(DraftRejectionReason::Trivial)
        ->and($draft->reason_note)->toBe('Too easy.')
        ->and(Item::query()->count())->toBe(0);
});

it('decides a draft once and never accepts invalid drafts', function (): void {
    ['instructor' => $instructor, 'admin' => $admin, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$pending, $invalid] = pendingDrafts($instructor, $course, $version, [[], ['quote_start' => 900]]);

    app(RejectItemDraft::class)->handle($admin, $pending, DraftRejectionReason::Ambiguous);

    expect(fn () => app(AcceptItemDraft::class)->handle($instructor, $pending))->toThrow(DraftAlreadyDecided::class)
        ->and(fn () => app(RejectItemDraft::class)->handle($instructor, $pending, DraftRejectionReason::Trivial))->toThrow(DraftAlreadyDecided::class)
        ->and(fn () => app(AcceptItemDraft::class)->handle($instructor, $invalid))->toThrow(DraftAlreadyDecided::class)
        ->and(Item::query()->count())->toBe(0)
        ->and($pending->refresh()->reason_code)->toBe(DraftRejectionReason::Ambiguous);
});

it('refuses to accept a draft whose passage changed', function (): void {
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version);
    SourceSection::query()->whereKey($draft->source_section_id)->update(['text_hash' => str_repeat('0', 64)]);

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->assertSee('The cited passage no longer matches the drafted text.')
        ->call('accept')
        ->assertSee('cannot be accepted');

    expect(Item::query()->count())->toBe(0)->and($draft->refresh()->status)->toBe(DraftStatus::Pending);
});

it('lets TAs read drafts but not decide or request them, and keeps learners out', function (): void {
    ['instructor' => $instructor, 'ta' => $ta, 'learner' => $learner, 'course' => $course] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version);

    $this->actingAs($learner)->get(route('drafts.index', $course))->assertForbidden();
    $this->actingAs($ta)->get(route('drafts.index', $course))->assertOk()->assertDontSee(__('Draft items'));

    Livewire::actingAs($ta)->test(DraftWorkbench::class, ['course' => $course])
        ->assertSet('canDecide', false)
        ->call('accept')
        ->assertForbidden();

    Livewire::actingAs($ta)->test(DraftWorkbench::class, ['course' => $course])
        ->call('requestDrafts')
        ->assertForbidden();

    expect($draft->refresh()->status)->toBe(DraftStatus::Pending);
});

it('never shows or decides another course’s draft', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'organization' => $organization] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    [$draft] = pendingDrafts($instructor, $course, $version);
    $other = Course::factory()->for($organization)->create();
    $organization->members()->updateExistingPivot($instructor->id, ['role' => 'admin']);

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $other])
        ->set('selectedId', $draft->id)
        ->call('accept')
        ->assertNotFound();

    Livewire::actingAs($instructor)
        ->withQueryParams(['draft' => $draft->id])
        ->test(DraftWorkbench::class, ['course' => $other])
        ->assertSet('selectedId', null)
        ->assertDontSee('no-store directive forbids storing');

    expect($draft->refresh()->status)->toBe(DraftStatus::Pending);
});

it('requests drafts from the workbench with the mock provider', function (): void {
    config(['studyloop.ai.provider' => 'mock']);
    ['instructor' => $instructor, 'course' => $course] = cohortWithStaff();
    $section = sectionNamed(readyMaterial($instructor, $course), 'Cache-Control');

    Livewire::actingAs($instructor)
        ->test(DraftWorkbench::class, ['course' => $course])
        ->set('section_id', (string) $section->id)
        ->set('types', ['cloze'])
        ->set('count', 2)
        ->call('requestDrafts')
        ->assertHasNoErrors()
        ->assertSet('notice', __('Drafting queued. Drafts appear here when they are ready.'));

    expect(AiItemDraft::query()->where('status', DraftStatus::Pending->value)->count())->toBeGreaterThan(0)
        ->and(AiItemDraft::query()->pluck('type')->unique()->values()->all())->toBe([ItemType::Cloze]);
});

it('keeps AI items waiting for review out of published decks', function (): void {
    ['instructor' => $instructor, 'course' => $course, 'cohort' => $cohort] = cohortWithStaff();
    $version = readyMaterial($instructor, $course);
    $item = app(CreateItem::class)->handle($instructor, $course, ItemType::ShortAnswer, [
        'prompt' => 'Which header carries a validator?', 'accepted_answers' => ['ETag'], 'source' => spanOf($version, 'Validators', 'An ETag lets a cache revalidate.'),
    ], ItemOrigin::Ai);
    $deck = app(CreateDeck::class)->handle($instructor, $cohort, 'Week 1');
    app(SetDeckItems::class)->handle($deck, [$item->id]);

    try {
        app(PublishDeck::class)->handle($instructor, $deck);
        $this->fail('The deck was published.');
    } catch (DeckNotPublishable $exception) {
        expect($exception->problems)->toBe([$item->id => 'awaiting_review']);
    }
});
