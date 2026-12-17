<?php

declare(strict_types=1);

namespace App\Livewire\Reviews;

use App\Actions\Disputes\DisputeNotAllowed;
use App\Actions\Disputes\OpenDispute;
use App\Actions\Explanations\ExplanationNotAvailable;
use App\Actions\Explanations\RequestExplanation;
use App\Actions\Reviews\IdempotencyKeyReused;
use App\Actions\Reviews\ItemNotReviewable;
use App\Actions\Reviews\StaleReviewState;
use App\Actions\Reviews\SubmitReview;
use App\Enums\DisputeReason;
use App\Enums\ItemType;
use App\Enums\RecallRating;
use App\Models\AiExplanation;
use App\Models\Cohort;
use App\Models\Dispute;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Reviews\AnswerGrader;
use App\Support\Reviews\CardSnapshot;
use App\Support\Reviews\DueQueue;
use App\Support\Reviews\InvalidReviewResponse;
use App\Support\Security\ActionThrottle;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use StudyLoop\Scheduler\StudyDay;

/**
 * A learner's review session: one card at a time from the due queue.
 *
 * 1. "Check" grades the answer without storing anything.
 * 2. A wrong answer is stored right away; a correct one asks how hard it
 *    was to recall (hard / good / easy) and is stored with that rating.
 *
 * Each card gets one idempotency key when it is shown, so a double click
 * or a retried request stores one review. The card's state version goes
 * with the answer; if another tab answered the card first, this tab is
 * told so and moves on. Leaving mid-card stores nothing, and the queue is
 * rebuilt from the database, so a session resumes where it stopped.
 *
 * Once a card is answered, "Why?" asks for the item's cached explanation
 * ({@see RequestExplanation}); the panel polls while it is being written
 * and shows it with its quote from the course material, or the "not
 * covered" fallback.
 *
 * "Dispute this card" sends the card, as shown, to the cohort's TA queue
 * with a reason ({@see OpenDispute}); the learner then sees the dispute's
 * status and, once decided, the outcome and the TA's note.
 */
#[Layout('components.layouts.app')]
final class ReviewSession extends Component
{
    public Cohort $cohort;

    /** @var array{deckVersionId: int, deckTitle: string, item: array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null}, stateVersion: int, isNew: bool}|null */
    public ?array $card = null;

    public ?int $choice = null;

    /** @var list<string> */
    public array $blanks = [];

    public string $text = '';

    public string $idempotencyKey = '';

    public int $shownAt = 0;

    /** answering → rating (correct, waiting for a recall rating) → feedback */
    public string $phase = 'answering';

    /** @var array{correct: bool, expected: list<string>, dueOn: string|null}|null */
    public ?array $feedback = null;

    public ?string $notice = null;

    public ?int $explanationId = null;

    public bool $disputing = false;

    public string $disputeReason = '';

    public string $disputeNote = '';

    public function mount(Cohort $cohort): void
    {
        Gate::authorize('review', $cohort);

        $this->cohort = $cohort;
        $this->loadNext();
    }

    public function check(AnswerGrader $grader, SubmitReview $submit): void
    {
        $this->authorizeReview();

        if ($this->card === null || $this->phase !== 'answering') {
            return;
        }

        try {
            $graded = $grader->grade($this->snapshot(), $this->response());
        } catch (InvalidReviewResponse $invalid) {
            $this->addError('answer', $invalid->getMessage());

            return;
        } catch (ItemNotReviewable) {
            $this->moveOn(__('This card is no longer available.'));

            return;
        }

        if ($graded->correct) {
            $this->phase = 'rating';
            $this->feedback = ['correct' => true, 'expected' => $graded->expected, 'dueOn' => null];

            return;
        }

        $this->store($submit, null);
    }

    public function rate(string $rating, SubmitReview $submit): void
    {
        $this->authorizeReview();

        $recall = RecallRating::tryFrom($rating);
        if ($this->card === null || $this->phase !== 'rating' || $recall === null) {
            return;
        }

        $this->store($submit, $recall);
    }

    public function why(RequestExplanation $request, ActionThrottle $throttle): void
    {
        $this->authorizeReview();

        if ($this->card === null || $this->phase !== 'feedback') {
            return;
        }

        $wait = $throttle->attempt('explanations', $this->user());
        if ($wait !== null) {
            $this->addError('why', __('Too many explanation requests. Try again in :seconds seconds.', ['seconds' => $wait]));

            return;
        }

        try {
            $this->explanationId = $request->handle($this->user(), $this->cohort, $this->card['deckVersionId'], $this->card['item']['item_id'])->id;
        } catch (ExplanationNotAvailable $refused) {
            $this->addError('why', $refused->getMessage());
        } catch (ItemNotReviewable) {
            $this->moveOn(__('This card is no longer available.'));
        }
    }

    public function startDispute(): void
    {
        $this->authorizeReview();

        if ($this->card !== null && $this->phase === 'feedback') {
            $this->resetErrorBag();
            $this->disputing = true;
        }
    }

    public function cancelDispute(): void
    {
        $this->disputing = false;
        $this->disputeReason = '';
        $this->disputeNote = '';
        $this->resetErrorBag();
    }

    public function dispute(OpenDispute $open, ActionThrottle $throttle): void
    {
        $this->authorizeReview();
        $this->resetErrorBag();

        if ($this->card === null || $this->phase !== 'feedback' || ! $this->disputing) {
            return;
        }

        $reason = DisputeReason::tryFrom($this->disputeReason);
        if ($reason === null) {
            $this->addError('disputeReason', __('Choose what is wrong with the card.'));

            return;
        }

        $wait = $throttle->attempt('disputes', $this->user());
        if ($wait !== null) {
            $this->addError('dispute', __('Too many disputes in the last hour. Try again in :minutes minutes.', ['minutes' => (int) ceil($wait / 60)]));

            return;
        }

        try {
            $open->handle($this->user(), $this->cohort, $this->card['deckVersionId'], $this->card['item']['item_id'], $reason, $this->disputeNote);
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $messages) {
                $this->addError('disputeNote', $messages[0]);
            }

            return;
        } catch (DisputeNotAllowed $refused) {
            $this->addError('dispute', $refused->getMessage());

            return;
        } catch (ItemNotReviewable) {
            $this->moveOn(__('This card is no longer available.'));

            return;
        }

        $this->cancelDispute();
    }

    public function next(): void
    {
        $this->authorizeReview();

        if ($this->phase === 'feedback') {
            $this->loadNext();
        }
    }

    public function render(): View
    {
        $today = $this->today();

        return view('livewire.reviews.review-session', [
            'remaining' => count(DueQueue::for($this->user(), $this->cohort, $today)),
            'reviewedToday' => DueQueue::reviewedOn($this->user(), $this->cohort, $today),
            'ratings' => RecallRating::cases(),
            'type' => $this->card === null ? null : ItemType::from($this->card['item']['type']),
            'explanation' => $this->explanation(),
            'dispute' => $this->currentDispute(),
            'disputeReasons' => DisputeReason::cases(),
        ])->title(__('Review'));
    }

    private function store(SubmitReview $submit, ?RecallRating $rating): void
    {
        if ($this->card === null) {
            return;
        }

        try {
            $outcome = $submit->handle(
                $this->user(),
                $this->cohort,
                $this->card['deckVersionId'],
                $this->card['item']['item_id'],
                $this->card['stateVersion'],
                $this->response(),
                $rating,
                $this->idempotencyKey,
                max(0, (int) (microtime(true) * 1000) - $this->shownAt),
            );
        } catch (StaleReviewState) {
            $this->moveOn(__('You already answered this card in another tab or window, so this answer was not counted.'));

            return;
        } catch (ItemNotReviewable) {
            $this->moveOn(__('This card is no longer available.'));

            return;
        } catch (IdempotencyKeyReused|InvalidReviewResponse $refused) {
            $this->addError('answer', $refused->getMessage());

            return;
        }

        $this->phase = 'feedback';
        $this->feedback = ['correct' => $outcome->correct(), 'expected' => $outcome->expected, 'dueOn' => $outcome->dueOn()];
    }

    private function loadNext(): void
    {
        $queue = DueQueue::for($this->user(), $this->cohort, $this->today());
        $next = $queue[0] ?? null;

        $this->resetErrorBag();
        $this->phase = 'answering';
        $this->feedback = null;
        $this->choice = null;
        $this->text = '';
        $this->idempotencyKey = (string) Str::uuid();
        $this->shownAt = (int) (microtime(true) * 1000);

        $this->card = $next === null ? null : [
            'deckVersionId' => $next->deckVersionId,
            'deckTitle' => $next->deckTitle,
            'item' => $next->item,
            'stateVersion' => $next->stateVersion,
            'isNew' => $next->isNew(),
        ];
        $this->notice = null;
        $this->explanationId = null;
        $this->disputing = false;
        $this->disputeReason = '';
        $this->disputeNote = '';

        // One input per gap; the count comes from the snapshot's key, not
        // from the masked prompt text.
        $gaps = $next !== null && $next->item['type'] === ItemType::Cloze->value
            ? count(CardSnapshot::find($this->cohort, $next->deckVersionId, $next->item['item_id'])['answer']['blanks'] ?? [])
            : 0;
        $this->blanks = array_fill(0, $gaps, '');
    }

    /**
     * The explanation asked for on the current card, re-read every render
     * and only if it belongs to the item version on screen (the id is a
     * public property the browser could change), with where its quote
     * comes from.
     *
     * @return array{row: AiExplanation, source: string|null}|null
     */
    private function explanation(): ?array
    {
        if ($this->explanationId === null || $this->card === null || $this->phase !== 'feedback') {
            return null;
        }

        $row = AiExplanation::query()
            ->whereKey($this->explanationId)
            ->where('item_id', $this->card['item']['item_id'])
            ->where('item_version', $this->card['item']['item_version'])
            ->first();

        if ($row === null) {
            return null;
        }

        $section = $row->source_section_id === null ? null : SourceSection::query()->with('materialVersion.material:id,title')->find($row->source_section_id);
        $title = $section?->materialVersion?->material?->title;
        $source = $title === null ? null : ($section->heading === null ? $title : $title.' › '.$section->heading);

        return ['row' => $row, 'source' => $source];
    }

    /**
     * The learner's own dispute of the card on screen (this item version).
     */
    private function currentDispute(): ?Dispute
    {
        if ($this->card === null || $this->phase !== 'feedback') {
            return null;
        }

        return Dispute::query()
            ->where('user_id', $this->user()->id)
            ->where('cohort_id', $this->cohort->id)
            ->where('item_id', $this->card['item']['item_id'])
            ->where('item_version', $this->card['item']['item_version'])
            ->first();
    }

    private function moveOn(string $notice): void
    {
        $this->loadNext();
        $this->notice = $notice;
    }

    /**
     * @return array<string, mixed>
     */
    private function response(): array
    {
        return match (ItemType::tryFrom($this->card['item']['type'] ?? '')) {
            ItemType::MultipleChoice => ['choice' => $this->choice],
            ItemType::Cloze => ['blanks' => $this->blanks],
            default => ['text' => $this->text],
        };
    }

    /**
     * @return array{item_id: int, item_version: int, type: string, prompt: string, choices: list<string>|null, answer: array<string, mixed>}
     */
    private function snapshot(): array
    {
        return CardSnapshot::find($this->cohort, (int) $this->card['deckVersionId'], (int) $this->card['item']['item_id']);
    }

    private function today(): StudyDay
    {
        return StudyDay::at(now(), $this->user()->timezone());
    }

    private function authorizeReview(): void
    {
        Gate::authorize('review', $this->cohort);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
