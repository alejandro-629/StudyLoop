<?php

declare(strict_types=1);

namespace App\Livewire\Drafts;

use App\Actions\Drafts\AcceptItemDraft;
use App\Actions\Drafts\DraftAlreadyDecided;
use App\Actions\Drafts\DraftSourceChanged;
use App\Actions\Drafts\RejectItemDraft;
use App\Actions\Drafts\RequestItemDrafts;
use App\Enums\DraftRejectionReason;
use App\Enums\DraftStatus;
use App\Enums\ItemType;
use App\Enums\MaterialStatus;
use App\Models\AiDraftRun;
use App\Models\AiItemDraft;
use App\Models\Course;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Ai\TokenBudget;
use App\Support\Drafts\DraftChannel;
use App\Support\Materials\HighlightedText;
use App\Support\Security\ActionThrottle;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The instructor's review workbench for AI drafts: the cited passage
 * highlighted in its section on one side, the proposal in an editable
 * form on the other, and accept / reject-with-reason. Staff who may only
 * read the item bank (TAs) see everything but cannot request or decide.
 * Every action re-checks the policy and loads the draft scoped to the
 * course, so a tampered id behaves like a missing one.
 *
 * With Reverb running, the page joins the course's presence channel
 * ({@see DraftChannel}): new and finished runs reload the list, a draft
 * decided by a co-reviewer is announced, and the reviewers who have the
 * workbench open are listed. Without it the page polls while a run is
 * active, as before.
 */
#[Layout('components.layouts.app')]
final class DraftWorkbench extends Component
{
    public const LIST_LIMIT = 50;

    public Course $course;

    #[Locked]
    public bool $canDecide = false;

    #[Url(as: 'status')]
    public string $filter = 'pending';

    #[Url(as: 'draft')]
    public ?int $selectedId = null;

    // Request form.
    public ?string $section_id = null;

    /** @var list<string> */
    public array $types = ['multiple_choice', 'cloze', 'short_answer'];

    public int $count = 5;

    // Review form, filled from the selected draft.
    public string $prompt = '';

    /** @var list<string> */
    public array $choices = [];

    public ?string $correct_choice = null;

    /** @var list<string> */
    public array $accepted_answers = [];

    public string $reason = '';

    public string $note = '';

    public ?string $notice = null;

    public function mount(Course $course): void
    {
        Gate::authorize('viewItems', $course);

        $this->course = $course;
        $this->canDecide = Gate::allows('manageItems', $course);

        if (DraftStatus::tryFrom($this->filter) === null) {
            $this->filter = DraftStatus::Pending->value;
        }

        $this->select($this->selectedId);
    }

    public function updatedFilter(): void
    {
        if (DraftStatus::tryFrom($this->filter) === null) {
            $this->filter = DraftStatus::Pending->value;
        }

        $this->select(null);
    }

    public function select(?int $draftId): void
    {
        $draft = $draftId === null ? null : $this->draft($draftId);
        $draft ??= $this->drafts()->first();

        $this->selectedId = $draft?->id;
        $this->resetErrorBag();
        $this->reason = '';
        $this->note = '';
        $this->fillForm($draft);
    }

    public function selectNext(int $step = 1): void
    {
        $ids = $this->drafts()->modelKeys();
        $index = array_search($this->selectedId, $ids, true);

        if ($ids !== []) {
            $next = $index === false ? 0 : max(0, min(count($ids) - 1, $index + $step));
            $this->select($ids[$next]);
        }
    }

    public function requestDrafts(RequestItemDrafts $request, ActionThrottle $throttle): void
    {
        Gate::authorize('manageItems', $this->course);
        $this->resetErrorBag();
        $this->notice = null;

        $wait = $throttle->attempt('drafts', $this->user());
        if ($wait !== null) {
            $this->addError('budget', __('Too many drafting requests. Try again in :seconds seconds.', ['seconds' => $wait]));

            return;
        }

        $types = array_values(array_filter(array_map(ItemType::tryFrom(...), $this->types)));
        $sectionId = $this->section_id === null || $this->section_id === '' ? 0 : (int) $this->section_id;

        $run = $request->handle($this->user(), $this->course, $sectionId, $types, $this->count);

        $this->notice = $run->wasRecentlyCreated
            ? __('Drafting queued. Drafts appear here when they are ready.')
            : __('Drafts for this section are already being written.');
    }

    public function accept(AcceptItemDraft $accept): void
    {
        Gate::authorize('manageItems', $this->course);
        $this->resetErrorBag();
        $this->notice = null;

        $draft = $this->draft((int) $this->selectedId);
        abort_if($draft === null, 404);

        $edits = [
            'prompt' => $this->prompt,
            'choices' => $this->choices,
            'correct_choice' => $this->correct_choice,
            'accepted_answers' => array_values(array_filter($this->accepted_answers, fn (string $answer): bool => trim($answer) !== '')),
        ];

        try {
            $item = $accept->handle($this->user(), $draft, $draft->type === ItemType::MultipleChoice ? $edits : [...$edits, 'choices' => [], 'correct_choice' => null]);
        } catch (DraftAlreadyDecided) {
            $this->notice = __('This draft was already decided by someone else.');
            $this->select(null);

            return;
        } catch (DraftSourceChanged) {
            $this->notice = __('The cited passage changed since this was drafted, so it cannot be accepted. Reject it or write the item by hand.');

            return;
        }

        $this->notice = __('Accepted as draft item #:id. Publish a deck to make it available to learners.', ['id' => $item->id]);
        $this->selectNext(0);
    }

    public function reject(RejectItemDraft $reject): void
    {
        Gate::authorize('manageItems', $this->course);
        $this->resetErrorBag();
        $this->notice = null;

        $draft = $this->draft((int) $this->selectedId);
        abort_if($draft === null, 404);

        $reason = DraftRejectionReason::tryFrom($this->reason);
        if ($reason === null) {
            throw ValidationException::withMessages(['reason' => __('Choose why the draft is rejected.')]);
        }

        try {
            $reject->handle($this->user(), $draft, $reason, $this->note);
        } catch (DraftAlreadyDecided) {
            $this->notice = __('This draft was already decided by someone else.');
        }

        $this->notice ??= __('Draft rejected.');
        $this->select(null);
    }

    /**
     * Called by the live channel when a draft was accepted or rejected.
     * Only reads: the draft is loaded scoped to the course, and the list
     * is rendered again either way.
     */
    public function draftDecided(int $draftId): void
    {
        $draft = $this->draft($draftId);

        if ($draft === null || $draft->status === DraftStatus::Pending || $draft->id !== $this->selectedId) {
            return;
        }

        if ($draft->decided_by !== Auth::id()) {
            $this->select(null);
            $this->notice = __('Another reviewer just decided the draft you were looking at.');
        }
    }

    public function addChoice(): void
    {
        if (count($this->choices) < 6) {
            $this->choices[] = '';
        }
    }

    public function addAnswer(): void
    {
        if (count($this->accepted_answers) < 10) {
            $this->accepted_answers[] = '';
        }
    }

    public function render(): View
    {
        $drafts = $this->drafts();
        $selected = $this->selectedId === null ? null : $drafts->firstWhere('id', $this->selectedId) ?? $this->draft($this->selectedId);
        $runs = AiDraftRun::query()
            ->where('course_id', $this->course->id)
            ->with('sourceSection')
            ->withSum('usageRecords as input_tokens_used', 'input_tokens')
            ->withSum('usageRecords as output_tokens_used', 'output_tokens')
            ->withSum('usageRecords as model_ms', 'latency_ms')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('livewire.drafts.draft-workbench', [
            'drafts' => $drafts,
            'selected' => $selected,
            'source' => $selected === null ? null : $this->source($selected),
            'runs' => $runs,
            'polling' => $runs->contains(fn (AiDraftRun $run): bool => $run->status->isActive()),
            'counts' => $this->counts(),
            'statuses' => DraftStatus::cases(),
            'itemTypes' => ItemType::cases(),
            'reasons' => DraftRejectionReason::cases(),
            'sectionGroups' => $this->canDecide ? $this->sectionGroups() : [],
            'budget' => $this->budget(),
            'liveChannel' => DraftChannel::name($this->course->id),
        ])->title(__('AI drafts'));
    }

    /**
     * The organization's token use this month, for the request form.
     *
     * @return array{used: int, limit: int, resets: string}
     */
    private function budget(): array
    {
        $budget = app(TokenBudget::class);

        return [
            'used' => $budget->usedThisMonth($this->course->organization_id),
            'limit' => $budget->limit(),
            'resets' => $budget->period()[1]->toDateString(),
        ];
    }

    /**
     * @return Collection<int, AiItemDraft>
     */
    private function drafts(): Collection
    {
        return AiItemDraft::query()
            ->where('course_id', $this->course->id)
            ->where('status', $this->filter)
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    private function draft(int $id): ?AiItemDraft
    {
        return AiItemDraft::query()->whereKey($id)->where('course_id', $this->course->id)->first();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        /** @var array<string, int> $counts */
        $counts = AiItemDraft::query()
            ->where('course_id', $this->course->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return $counts;
    }

    /**
     * The section the draft was written from, with the cited span
     * highlighted, and whether the span still reads the drafted text.
     *
     * @return array{heading: string|null, segments: list<array{text: string, highlighted: bool}>, intact: bool}|null
     */
    private function source(AiItemDraft $draft): ?array
    {
        $section = SourceSection::query()->find($draft->source_section_id);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

        if ($section === null || $version?->normalized_text === null) {
            return null;
        }

        $text = mb_substr($version->normalized_text, $section->start, $section->length(), 'UTF-8');
        $range = $draft->span_start === null || $draft->span_end === null ? null : ['start' => $draft->span_start, 'end' => $draft->span_end];

        return [
            'heading' => $section->heading,
            'segments' => HighlightedText::segments($text, $section->start, $range),
            'intact' => $draft->status !== DraftStatus::Pending || AcceptItemDraft::sourceIntact($draft),
        ];
    }

    private function fillForm(?AiItemDraft $draft): void
    {
        $payload = $draft === null ? [] : $draft->payload;
        $strings = fn (mixed $value): array => is_array($value) ? array_values(array_map(fn (mixed $entry): string => is_scalar($entry) ? (string) $entry : '', $value)) : [];

        $this->prompt = is_string($payload['prompt'] ?? null) ? $payload['prompt'] : '';
        $this->choices = $strings($payload['choices'] ?? null);
        $this->correct_choice = is_int($payload['correct_choice'] ?? null) ? (string) $payload['correct_choice'] : null;
        $this->accepted_answers = $strings($payload['accepted_answers'] ?? null);
    }

    /**
     * @return list<array{label: string, sections: list<array{id: int, label: string}>}>
     */
    private function sectionGroups(): array
    {
        return MaterialVersion::query()
            ->where('course_id', $this->course->id)
            ->where('status', MaterialStatus::Ready->value)
            ->with(['material', 'sections'])
            ->orderBy('material_id')
            ->orderByDesc('version')
            ->get()
            ->map(fn (MaterialVersion $version): array => [
                'label' => __(':title · version :version', ['title' => $version->material->title, 'version' => $version->version]),
                'sections' => $version->sections->map(fn (SourceSection $section): array => [
                    'id' => $section->id,
                    'label' => $section->heading ?? __('Section :n', ['n' => $section->position]),
                ])->values()->all(),
            ])->values()->all();
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
