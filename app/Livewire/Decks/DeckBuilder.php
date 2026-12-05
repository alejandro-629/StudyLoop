<?php

declare(strict_types=1);

namespace App\Livewire\Decks;

use App\Actions\Decks\DeckNotPublishable;
use App\Actions\Decks\DeckUnchanged;
use App\Actions\Decks\PublishDeck;
use App\Actions\Decks\SetDeckItems;
use App\Enums\ItemStatus;
use App\Models\Cohort;
use App\Models\Deck;
use App\Models\DeckVersion;
use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Choose and order a deck's items, then publish an immutable version.
 * The list is edited in the browser and only stored on "Save" (or right
 * before publishing) through {@see SetDeckItems}, which re-checks that
 * every item belongs to the course and is not retired.
 */
#[Layout('components.layouts.app')]
final class DeckBuilder extends Component
{
    public Cohort $cohort;

    public Deck $deck;

    /** @var list<int> working list, in deck order */
    public array $itemIds = [];

    public string $search = '';

    public bool $dirty = false;

    /** @var array<int, string> item id => reason code from the last publish attempt */
    public array $problems = [];

    public ?string $notice = null;

    public function mount(Cohort $cohort, Deck $deck): void
    {
        Gate::authorize('manageDecks', $cohort);
        abort_if($deck->cohort_id !== $cohort->id, 404);

        $this->cohort = $cohort;
        $this->deck = $deck;
        $this->itemIds = array_map(intval(...), $deck->items()->pluck('items.id')->all());
    }

    public function add(int $itemId): void
    {
        $this->authorizeManage();

        $usable = Item::query()
            ->whereKey($itemId)
            ->where('course_id', $this->deck->course_id)
            ->where('status', '!=', ItemStatus::Retired->value)
            ->exists();

        if ($usable && ! in_array($itemId, $this->itemIds, true)) {
            $this->itemIds[] = $itemId;
            $this->changed();
        }
    }

    public function remove(int $itemId): void
    {
        $this->authorizeManage();

        $this->itemIds = array_values(array_filter($this->itemIds, fn (int $id): bool => $id !== $itemId));
        unset($this->problems[$itemId]);
        $this->changed();
    }

    public function move(int $itemId, int $offset): void
    {
        $this->authorizeManage();

        $from = array_search($itemId, $this->itemIds, true);
        if ($from === false) {
            return;
        }

        $to = $from + ($offset < 0 ? -1 : 1);
        if ($to < 0 || $to >= count($this->itemIds)) {
            return;
        }

        [$this->itemIds[$from], $this->itemIds[$to]] = [$this->itemIds[$to], $this->itemIds[$from]];
        $this->changed();
    }

    public function save(SetDeckItems $setItems): void
    {
        $this->authorizeManage();

        $setItems->handle($this->deck, $this->cleanIds());
        $this->dirty = false;
        $this->notice = __('Item list saved. Learners see the change once the deck is published.');
    }

    public function publish(SetDeckItems $setItems, PublishDeck $publish): void
    {
        $this->authorizeManage();

        if ($this->dirty) {
            $setItems->handle($this->deck, $this->cleanIds());
            $this->dirty = false;
        }

        $this->problems = [];

        try {
            $version = $publish->handle($this->user(), $this->deck);
        } catch (DeckNotPublishable $refused) {
            $this->problems = $refused->problems;
            $this->addError('publish', $refused->problems === []
                ? __('Add at least one item before publishing.')
                : __('Some items cannot be published. Fix or remove the marked items.'));

            return;
        } catch (DeckUnchanged $unchanged) {
            $this->notice = __('Nothing to publish: version :version already has exactly this content.', ['version' => $unchanged->latest->version]);

            return;
        }

        $this->notice = __('Published version :version with :count items.', ['version' => $version->version, 'count' => $version->item_count]);
    }

    public function render(): View
    {
        $courseItems = fn () => Item::query()->where('course_id', $this->deck->course_id);

        /** @var Collection<int, Item> $chosen */
        $chosen = $courseItems()->whereIn('id', $this->itemIds)->get()->keyBy('id');
        $ordered = collect($this->itemIds)
            ->map(fn (int $id): ?Item => $chosen->get($id))
            ->filter()
            ->values();

        $term = trim($this->search);
        $available = $courseItems()
            ->whereNotIn('id', $this->itemIds)
            ->where('status', '!=', ItemStatus::Retired->value)
            ->when($term !== '', fn ($query) => $query->where('prompt', 'like', '%'.addcslashes($term, '\\%_').'%'))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $versions = $this->deck->versions()->get()->sortByDesc('version')->values();
        $latest = $versions->first();

        return view('livewire.decks.deck-builder', [
            'ordered' => $ordered,
            'available' => $available,
            'versions' => $versions,
            'publishedItemVersions' => $this->publishedItemVersions($latest),
        ])->title(__('Deck: :title', ['title' => $this->deck->title]));
    }

    /**
     * @return array<int, int> item id => item version in the latest published deck version
     */
    private function publishedItemVersions(?DeckVersion $latest): array
    {
        if ($latest === null) {
            return [];
        }

        $versions = [];
        foreach ($latest->items as $item) {
            $versions[$item['item_id']] = $item['item_version'];
        }

        return $versions;
    }

    /**
     * @return list<int>
     */
    private function cleanIds(): array
    {
        return array_values(array_unique(array_map(intval(...), $this->itemIds)));
    }

    private function changed(): void
    {
        $this->dirty = true;
        $this->notice = null;
    }

    private function authorizeManage(): void
    {
        Gate::authorize('manageDecks', $this->cohort);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
