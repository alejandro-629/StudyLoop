<section aria-labelledby="item-editor-heading" class="space-y-6">
    <div>
        <h1 id="item-editor-heading" class="text-2xl font-semibold tracking-tight">
            {{ $itemId === null ? __('New item') : __('Edit item (version :version)', ['version' => $loadedVersion]) }}
        </h1>
        <p class="text-stone-600">
            {{ $course->code }} · {{ $course->title }} ·
            <a href="{{ route('items.index', $course) }}" class="font-medium hover:underline">{{ __('Item bank') }}</a>
        </p>
    </div>

    @if ($conflict)
        <div role="alert" class="space-y-2 rounded border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950">
            <p>{{ __('Someone saved this item after you opened it. Your changes were not saved.') }}</p>
            <button type="button" wire:click="reload" class="rounded border border-amber-400 bg-white px-3 py-1 font-medium">
                {{ __('Load the latest version') }}
            </button>
        </div>
    @endif

    @if ($wasPublished)
        <p role="note" class="rounded border border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-950">
            {{ __('This item is in a published deck. Saving a change moves it back to draft; learners keep studying the published wording until the deck is published again.') }}
        </p>
    @endif

    <form wire:submit="save" class="space-y-6 rounded-lg border border-stone-200 bg-white p-4" novalidate>
        <fieldset class="space-y-2">
            <legend class="text-sm font-medium">{{ __('Type') }}</legend>
            @if ($itemId === null)
                <div class="flex flex-wrap gap-4">
                    @foreach ($types as $option)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="radio" name="type" value="{{ $option->value }}" wire:model.live="type">
                            {{ $option->label() }}
                        </label>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-stone-700">{{ \App\Enums\ItemType::from($type)->label() }} · {{ __('the type of an existing item cannot change') }}</p>
            @endif
            @error('type') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        </fieldset>

        <div class="space-y-1">
            <label for="prompt" class="block text-sm font-medium">{{ __('Prompt') }}</label>
            <textarea id="prompt" wire:model="prompt" rows="4" maxlength="2000"
                      aria-describedby="prompt-help @error('prompt') prompt-error @enderror"
                      @error('prompt') aria-invalid="true" @enderror
                      class="w-full rounded border border-stone-300 px-3 py-2"></textarea>
            <p id="prompt-help" class="text-sm text-stone-600">
                @if ($type === 'cloze')
                    {{ $clozeHelp }}
                @else
                    {{ __('Up to 2,000 characters.') }}
                @endif
            </p>
            @error('prompt')
                <div id="prompt-error" class="text-sm text-red-700">
                    @foreach ($errors->get('prompt') as $promptError) <p>{{ $promptError }}</p> @endforeach
                </div>
            @enderror
        </div>

        @if ($type === 'multiple_choice')
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">{{ __('Choices — mark the one correct answer') }}</legend>
                @foreach ($choices as $index => $choice)
                    <div wire:key="choice-{{ $index }}" class="space-y-1">
                        <div class="flex items-center gap-2">
                            <input type="radio" name="correct_choice" value="{{ $index }}" wire:model="correct_choice"
                                   id="correct-{{ $index }}" aria-label="{{ __('Choice :n is correct', ['n' => $index + 1]) }}">
                            <label for="choice-{{ $index }}" class="sr-only">{{ __('Choice :n', ['n' => $index + 1]) }}</label>
                            <input id="choice-{{ $index }}" type="text" maxlength="300" wire:model="choices.{{ $index }}"
                                   @error('choices.'.$index) aria-invalid="true" @enderror
                                   class="w-full rounded border border-stone-300 px-3 py-1.5">
                            @if (count($choices) > 2)
                                <button type="button" wire:click="removeChoice({{ $index }})" class="text-sm text-stone-600 hover:underline">
                                    {{ __('Remove') }}
                                </button>
                            @endif
                        </div>
                        @error('choices.'.$index) <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                @if (count($choices) < \App\Livewire\Items\ItemEditor::MAX_CHOICES)
                    <button type="button" wire:click="addChoice" class="text-sm font-medium hover:underline">{{ __('Add choice') }}</button>
                @endif
                @error('choices') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                @error('correct_choice') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            </fieldset>
        @elseif ($type === 'short_answer')
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">{{ __('Accepted answers') }}</legend>
                <p class="text-sm text-stone-600">{{ __('Case, accents and punctuation are ignored when answers are compared.') }}</p>
                @foreach ($accepted_answers as $index => $answer)
                    <div wire:key="answer-{{ $index }}" class="space-y-1">
                        <div class="flex items-center gap-2">
                            <label for="answer-{{ $index }}" class="sr-only">{{ __('Accepted answer :n', ['n' => $index + 1]) }}</label>
                            <input id="answer-{{ $index }}" type="text" maxlength="200" wire:model="accepted_answers.{{ $index }}"
                                   @error('accepted_answers.'.$index) aria-invalid="true" @enderror
                                   class="w-full rounded border border-stone-300 px-3 py-1.5">
                            @if (count($accepted_answers) > 1)
                                <button type="button" wire:click="removeAnswer({{ $index }})" class="text-sm text-stone-600 hover:underline">
                                    {{ __('Remove') }}
                                </button>
                            @endif
                        </div>
                        @error('accepted_answers.'.$index) <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                @if (count($accepted_answers) < \App\Livewire\Items\ItemEditor::MAX_ANSWERS)
                    <button type="button" wire:click="addAnswer" class="text-sm font-medium hover:underline">{{ __('Add answer') }}</button>
                @endif
                @error('accepted_answers') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            </fieldset>
        @endif

        <fieldset class="space-y-3">
            <legend class="text-sm font-medium">{{ __('Source passage (optional)') }}</legend>
            <div class="space-y-1">
                <label for="section_id" class="block text-sm">{{ __('Section') }}</label>
                <select id="section_id" wire:model="section_id" class="w-full rounded border border-stone-300 px-3 py-2"
                        @error('source.section_id') aria-invalid="true" @enderror>
                    <option value="">{{ __('No source') }}</option>
                    @foreach ($sectionGroups as $group)
                        <optgroup label="{{ $group['label'] }}">
                            @foreach ($group['sections'] as $section)
                                <option value="{{ $section['id'] }}">{{ $section['label'] }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('source.section_id') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <div class="space-y-1">
                <label for="passage" class="block text-sm">{{ __('Passage, copied exactly from the section') }}</label>
                <textarea id="passage" wire:model="passage" rows="3"
                          @error('passage') aria-invalid="true" @enderror
                          class="w-full rounded border border-stone-300 px-3 py-2"></textarea>
                @error('passage') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                @error('source') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
        </fieldset>

        <div class="flex items-center gap-4">
            <button type="submit" class="rounded bg-stone-900 px-4 py-2 font-medium text-white hover:bg-stone-700">{{ __('Save item') }}</button>
            <a href="{{ route('items.index', $course) }}" class="text-sm hover:underline">{{ __('Cancel') }}</a>
        </div>
    </form>
</section>
