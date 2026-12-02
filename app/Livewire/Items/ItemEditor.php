<?php

declare(strict_types=1);

namespace App\Livewire\Items;

use App\Actions\Items\CreateItem;
use App\Actions\Items\ItemVersionConflict;
use App\Actions\Items\UpdateItem;
use App\Enums\ItemOrigin;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\MaterialStatus;
use App\Models\Course;
use App\Models\Item;
use App\Models\MaterialVersion;
use App\Models\SourceSection;
use App\Models\User;
use App\Support\Items\ItemContentValidator;
use App\Support\Items\PassageLocator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Write or edit one item of a course's bank. All rules live in
 * {@see ItemContentValidator}; this component only
 * collects the input, turns a copied passage into offsets and shows the
 * errors next to the fields they belong to. Property names match the
 * validator's error keys (`choices.1`, `correct_choice`, …).
 */
#[Layout('components.layouts.app')]
final class ItemEditor extends Component
{
    public const MAX_CHOICES = 6;

    public const MAX_ANSWERS = 10;

    public Course $course;

    #[Locked]
    public ?int $itemId = null;

    /** The item version the form was loaded from; sent back on save. */
    #[Locked]
    public int $loadedVersion = 0;

    #[Locked]
    public bool $wasPublished = false;

    public string $type = 'multiple_choice';

    public string $prompt = '';

    /** @var list<string> */
    public array $choices = ['', ''];

    public ?string $correct_choice = null;

    /** @var list<string> */
    public array $accepted_answers = [''];

    public ?string $section_id = null;

    public string $passage = '';

    public bool $conflict = false;

    /** @var array{section_id: int, start: int, end: int}|null the span stored with the item */
    #[Locked]
    public ?array $storedSpan = null;

    public function mount(Course $course, ?Item $item = null): void
    {
        Gate::authorize('manageItems', $course);

        $this->course = $course;

        if ($item === null || ! $item->exists) {
            return;
        }

        abort_if($item->course_id !== $course->id, 404);
        abort_if($item->isRetired(), 403, __('Retired items cannot be edited.'));

        $this->fillFrom($item);
    }

    public function addChoice(): void
    {
        if (count($this->choices) < self::MAX_CHOICES) {
            $this->choices[] = '';
        }
    }

    public function removeChoice(int $index): void
    {
        if (! array_key_exists($index, $this->choices) || count($this->choices) <= 2) {
            return;
        }

        unset($this->choices[$index]);
        $this->choices = array_values($this->choices);

        // Keep the mark on the same choice, or drop it if that one went.
        if ($this->correct_choice !== null) {
            $correct = (int) $this->correct_choice;
            $this->correct_choice = match (true) {
                $correct === $index => null,
                $correct > $index => (string) ($correct - 1),
                default => $this->correct_choice,
            };
        }
    }

    public function addAnswer(): void
    {
        if (count($this->accepted_answers) < self::MAX_ANSWERS) {
            $this->accepted_answers[] = '';
        }
    }

    public function removeAnswer(int $index): void
    {
        if (array_key_exists($index, $this->accepted_answers) && count($this->accepted_answers) > 1) {
            unset($this->accepted_answers[$index]);
            $this->accepted_answers = array_values($this->accepted_answers);
        }
    }

    public function save(CreateItem $create, UpdateItem $update): void
    {
        Gate::authorize('manageItems', $this->course);

        $type = ItemType::tryFrom($this->type);
        if ($type === null) {
            throw ValidationException::withMessages(['type' => __('Choose an item type.')]);
        }

        $input = ['prompt' => $this->prompt, 'source' => $this->source()];

        if ($type === ItemType::MultipleChoice) {
            $input['choices'] = $this->choices;
            $input['correct_choice'] = $this->correct_choice;
        } elseif ($type === ItemType::ShortAnswer) {
            // Empty rows are leftovers of "Add answer", not answers.
            $input['accepted_answers'] = array_values(array_filter($this->accepted_answers, fn (string $answer): bool => trim($answer) !== ''));
        }

        $user = $this->user();

        if ($this->itemId === null) {
            $create->handle($user, $this->course, $type, $input, ItemOrigin::Manual);

            session()->flash('status', __('Item saved as a draft.'));
            $this->redirectRoute('items.index', $this->course);

            return;
        }

        $item = Item::query()->whereKey($this->itemId)->where('course_id', $this->course->id)->firstOrFail();

        try {
            $saved = $update->handle($user, $item, $this->loadedVersion, $input);
        } catch (ItemVersionConflict) {
            $this->conflict = true;

            return;
        }

        session()->flash('status', $saved->version === $this->loadedVersion
            ? __('Nothing changed.')
            : __('Item saved as version :version.', ['version' => $saved->version]));
        $this->redirectRoute('items.index', $this->course);
    }

    /**
     * Throw away the form and load what is stored now.
     */
    public function reload(): void
    {
        $item = Item::query()->whereKey($this->itemId)->where('course_id', $this->course->id)->firstOrFail();

        $this->resetErrorBag();
        $this->conflict = false;
        $this->fillFrom($item);
    }

    public function render(): View
    {
        return view('livewire.items.item-editor', [
            'types' => ItemType::cases(),
            'sectionGroups' => $this->sectionGroups(),
            'clozeHelp' => __('Write each gap as :gap; list alternatives as :alternatives. 1–5 gaps.', [
                'gap' => '{{answer}}',
                'alternatives' => '{{ETag|entity tag}}',
            ]),
        ])->title($this->itemId === null ? __('New item') : __('Edit item'));
    }

    /**
     * The `source` input for the validator: nothing, or the chosen
     * section with the passage turned into offsets.
     *
     * @return array{section_id: int, start: int, end: int}|null
     */
    private function source(): ?array
    {
        $sectionId = $this->section_id === null || $this->section_id === '' ? null : (int) $this->section_id;

        if ($sectionId === null) {
            if (trim($this->passage) !== '') {
                throw ValidationException::withMessages(['source.section_id' => __('Choose the section the passage comes from.')]);
            }

            return null;
        }

        $section = SourceSection::query()->find($sectionId);
        $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

        // Missing and foreign sections go to the validator, which treats them alike.
        if ($section === null || $version === null || $version->course_id !== $this->course->id) {
            return ['section_id' => $sectionId, 'start' => 0, 'end' => 0];
        }

        if (trim($this->passage) === '') {
            throw ValidationException::withMessages(['passage' => __('Paste the passage that supports this item.')]);
        }

        // An unchanged passage keeps its stored offsets, even when the same
        // words also appear earlier in the section.
        $stored = $this->storedSpan;
        if ($stored !== null && $stored['section_id'] === $section->id
            && PassageLocator::excerpt($version, $stored['start'], $stored['end']) === PassageLocator::normalize($this->passage)) {
            return $stored;
        }

        $span = PassageLocator::locate($version, $section, $this->passage);
        if ($span === null) {
            throw ValidationException::withMessages(['passage' => __('This passage does not appear in the chosen section. Copy it exactly from the section text.')]);
        }

        return ['section_id' => $section->id, ...$span];
    }

    private function fillFrom(Item $item): void
    {
        $this->itemId = $item->id;
        $this->loadedVersion = $item->version;
        $this->wasPublished = $item->status === ItemStatus::Published;
        $this->type = $item->type->value;
        $this->prompt = $item->prompt;
        $this->choices = $item->choices ?? ['', ''];

        $correct = $item->answer['correct_index'] ?? null;
        $this->correct_choice = is_int($correct) ? (string) $correct : null;

        $accepted = $item->answer['accepted'] ?? null;
        $this->accepted_answers = is_array($accepted) && $accepted !== [] ? array_values(array_map(strval(...), $accepted)) : [''];

        $this->section_id = null;
        $this->passage = '';
        $this->storedSpan = null;

        if ($item->hasSource()) {
            $section = SourceSection::query()->find($item->source_section_id);
            $version = $section === null ? null : MaterialVersion::query()->find($section->material_version_id);

            if ($section !== null && $version !== null) {
                $this->section_id = (string) $section->id;
                $this->passage = PassageLocator::excerpt($version, (int) $item->span_start, (int) $item->span_end);
                $this->storedSpan = ['section_id' => $section->id, 'start' => (int) $item->span_start, 'end' => (int) $item->span_end];
            }
        }
    }

    /**
     * Sections of every parsed version of this course's material, grouped
     * per version for the picker.
     *
     * @return list<array{label: string, sections: list<array{id: int, label: string}>}>
     */
    private function sectionGroups(): array
    {
        $versions = MaterialVersion::query()
            ->where('course_id', $this->course->id)
            ->where('status', MaterialStatus::Ready->value)
            ->with(['material', 'sections'])
            ->orderBy('material_id')
            ->orderByDesc('version')
            ->get();

        return $versions->map(fn (MaterialVersion $version): array => [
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
