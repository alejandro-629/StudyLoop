<?php

declare(strict_types=1);

namespace App\Livewire\Disputes;

use App\Actions\Disputes\DisputeAlreadyDecided;
use App\Actions\Disputes\ResolveDispute;
use App\Actions\Reviews\ItemNotReviewable;
use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Enums\ItemType;
use App\Models\Cohort;
use App\Models\Dispute;
use App\Models\User;
use App\Support\Items\ClozeText;
use App\Support\Reviews\CardSnapshot;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * A cohort's dispute queue for its TAs, instructors and org admins:
 * open disputes oldest first, each with the card as the learner saw it
 * (answer key included), the learner's answer, reason and note, and a
 * decision form (outcome + note, decided once). "Decided" lists the
 * latest decisions.
 */
#[Layout('components.layouts.app')]
final class DisputeQueue extends Component
{
    public const PAGE = 50;

    public Cohort $cohort;

    #[Url(as: 'show')]
    public string $show = 'open';

    public ?int $deciding = null;

    public string $resolution = '';

    public string $resolutionNote = '';

    public ?string $notice = null;

    public function mount(Cohort $cohort): void
    {
        Gate::authorize('resolveDisputes', $cohort);

        $this->cohort = $cohort;
        if (! in_array($this->show, ['open', 'decided'], true)) {
            $this->show = 'open';
        }
    }

    public function decide(int $disputeId): void
    {
        $this->authorizeQueue();
        $this->resetErrorBag();

        $this->deciding = $this->openDispute($disputeId)?->id;
        $this->resolution = '';
        $this->resolutionNote = '';
    }

    public function cancel(): void
    {
        $this->deciding = null;
        $this->resetErrorBag();
    }

    public function resolve(ResolveDispute $resolve): void
    {
        $this->authorizeQueue();
        $this->resetErrorBag();

        // The id is a public property; only this cohort's disputes count.
        $dispute = $this->deciding === null ? null : Dispute::query()
            ->where('cohort_id', $this->cohort->id)
            ->find($this->deciding);

        if ($dispute === null) {
            $this->deciding = null;

            return;
        }

        $resolution = DisputeResolution::tryFrom($this->resolution);
        if ($resolution === null) {
            $this->addError('resolution', __('Choose a decision.'));

            return;
        }

        try {
            $resolve->handle($this->user(), $dispute, $resolution, $this->resolutionNote);
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $messages) {
                $this->addError('resolutionNote', $messages[0]);
            }

            return;
        } catch (DisputeAlreadyDecided $decided) {
            $this->deciding = null;
            $this->notice = $decided->getMessage();

            return;
        }

        $this->deciding = null;
        $this->notice = __('Decision saved: :decision', ['decision' => $resolution->label()]);
    }

    public function render(): View
    {
        $this->authorizeQueue();

        $query = Dispute::query()
            ->where('cohort_id', $this->cohort->id)
            ->with(['learner:id,name', 'resolver:id,name', 'reviewLog:id,response,correct', 'item:id,status']);

        $disputes = $this->show === 'decided'
            ? $query->where('status', '!=', DisputeStatus::Open->value)->latest('resolved_at')->latest('id')->limit(self::PAGE)->get()
            : $query->where('status', DisputeStatus::Open->value)->oldest()->oldest('id')->limit(self::PAGE)->get();

        $openCount = Dispute::query()->where('cohort_id', $this->cohort->id)->where('status', DisputeStatus::Open->value)->count();

        return view('livewire.disputes.dispute-queue', [
            'rows' => $disputes->map(fn (Dispute $dispute): array => ['dispute' => $dispute, 'card' => $this->card($dispute)])->all(),
            'openCount' => $openCount,
            'resolutions' => DisputeResolution::cases(),
        ])->title(__('Disputes'));
    }

    /**
     * The card as the learner was shown it, with its answer key in words.
     *
     * @return array{type: ItemType, prompt: string, choices: list<string>|null, key: list<string>, answer: string|null}|null
     */
    private function card(Dispute $dispute): ?array
    {
        try {
            $item = CardSnapshot::find($this->cohort, $dispute->deck_version_id, $dispute->item_id);
        } catch (ItemNotReviewable) {
            return null;
        }

        $type = ItemType::from($item['type']);
        $answer = $item['answer'];
        $response = $dispute->reviewLog?->response;

        $key = match ($type) {
            ItemType::MultipleChoice => [is_int($answer['correct_index'] ?? null) ? (string) ($item['choices'][$answer['correct_index']] ?? '') : ''],
            ItemType::Cloze => array_map(
                fn (array $alternatives): string => implode(' / ', $alternatives),
                $answer['blanks'] ?? array_map(ClozeText::alternatives(...), ClozeText::gaps($item['prompt'])),
            ),
            ItemType::ShortAnswer => array_values($answer['accepted'] ?? []),
        };

        $given = match (true) {
            $response === null => null,
            $type === ItemType::MultipleChoice => isset($response['choice']) ? (string) ($item['choices'][(int) $response['choice']] ?? '') : null,
            $type === ItemType::Cloze => implode(' · ', array_map('strval', (array) ($response['blanks'] ?? []))),
            default => isset($response['text']) ? (string) $response['text'] : null,
        };

        return [
            'type' => $type,
            'prompt' => $type === ItemType::Cloze ? ClozeText::masked($item['prompt']) : $item['prompt'],
            'choices' => $item['choices'],
            'key' => $key,
            'answer' => $given,
        ];
    }

    private function openDispute(int $id): ?Dispute
    {
        return Dispute::query()
            ->where('cohort_id', $this->cohort->id)
            ->where('status', DisputeStatus::Open->value)
            ->find($id);
    }

    private function authorizeQueue(): void
    {
        // Re-checked on every request: a role removed meanwhile stops the page.
        Gate::authorize('resolveDisputes', $this->cohort);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
