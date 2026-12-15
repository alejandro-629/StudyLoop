<section aria-labelledby="review-heading" class="mx-auto max-w-2xl space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-2">
        <div>
            <h1 id="review-heading" class="text-2xl font-semibold tracking-tight">{{ __('Review') }}</h1>
            <p class="text-stone-600">
                {{ $cohort->name }} ·
                <a href="{{ route('decks.index', $cohort) }}" class="font-medium hover:underline">{{ __('Decks') }}</a>
            </p>
        </div>
        <p class="text-sm text-stone-600" data-progress>
            {{ trans_choice(':count reviewed today|:count reviewed today', $reviewedToday) }} ·
            {{ trans_choice(':count card left|:count cards left', $remaining) }}
        </p>
    </div>

    @if ($notice !== null)
        <p role="status" class="rounded border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">{{ $notice }}</p>
    @endif

    @if ($card === null)
        <div class="space-y-2 rounded-lg border border-stone-200 bg-white p-6">
            <h2 class="text-lg font-medium">{{ __('You are done for today') }}</h2>
            <p class="text-sm text-stone-600">
                {{ $reviewedToday > 0
                    ? __('Nothing else is due. Cards come back on the day they are scheduled.')
                    : __('Nothing is due right now. New cards appear when your instructor publishes a deck.') }}
            </p>
        </div>
    @else
        <article wire:key="card-{{ $idempotencyKey }}" class="space-y-4 rounded-lg border border-stone-200 bg-white p-6" aria-labelledby="card-prompt">
            <p class="text-sm text-stone-600">
                {{ $card['deckTitle'] }} · {{ $type?->label() }}
                @if ($card['isNew'])
                    · <span class="font-medium text-emerald-800">{{ __('New') }}</span>
                @endif
            </p>

            <form wire:submit="check" class="space-y-4">
                @if ($type === \App\Enums\ItemType::MultipleChoice)
                    <fieldset class="space-y-2" @disabled($phase !== 'answering')>
                        <legend id="card-prompt" class="mb-2 text-lg">{{ $card['item']['prompt'] }}</legend>
                        @foreach ($card['item']['choices'] ?? [] as $index => $choiceText)
                            <label class="flex cursor-pointer items-start gap-3 rounded border border-stone-200 px-4 py-3 hover:bg-stone-50">
                                <input type="radio" name="choice" value="{{ $index }}" wire:model="choice" class="mt-1">
                                <span>{{ $choiceText }}</span>
                            </label>
                        @endforeach
                    </fieldset>
                @elseif ($type === \App\Enums\ItemType::Cloze)
                    <fieldset class="space-y-2" @disabled($phase !== 'answering')>
                        <legend id="card-prompt" class="mb-2 text-lg">{{ $card['item']['prompt'] }}</legend>
                        @foreach ($blanks as $index => $blank)
                            <label class="block text-sm">
                                <span class="text-stone-700">{{ __('Gap :n', ['n' => $index + 1]) }}</span>
                                <input type="text" wire:model="blanks.{{ $index }}" maxlength="{{ \App\Support\Reviews\AnswerGrader::MAX_TEXT }}" autocomplete="off"
                                       class="mt-1 w-full rounded border border-stone-300 px-3 py-2">
                            </label>
                        @endforeach
                    </fieldset>
                @else
                    <div class="space-y-2">
                        <label for="answer-text" id="card-prompt" class="block text-lg">{{ $card['item']['prompt'] }}</label>
                        <input id="answer-text" type="text" wire:model="text" maxlength="{{ \App\Support\Reviews\AnswerGrader::MAX_TEXT }}" autocomplete="off"
                               @disabled($phase !== 'answering') class="w-full rounded border border-stone-300 px-3 py-2">
                    </div>
                @endif

                @error('answer')
                    <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
                @enderror

                @if ($phase === 'answering')
                    <button type="submit" wire:loading.attr="disabled"
                            class="rounded bg-stone-900 px-5 py-3 font-medium text-white hover:bg-stone-700 disabled:opacity-50">{{ __('Check') }}</button>
                @endif
            </form>

            {{-- Feedback is announced to screen readers as soon as it appears. --}}
            <div aria-live="polite" class="space-y-3">
                @if ($feedback !== null)
                    @if ($feedback['correct'])
                        <p class="font-medium text-emerald-800" data-feedback="correct">{{ __('Correct.') }}</p>
                    @else
                        <p class="font-medium text-red-800" data-feedback="incorrect">
                            {{ __('Not quite. The answer is: :answer', ['answer' => implode(' · ', $feedback['expected'])]) }}
                        </p>
                    @endif

                    @if ($phase === 'rating')
                        <div class="space-y-2">
                            <p id="rating-label" class="text-sm text-stone-700">{{ __('How easy was it to remember?') }}</p>
                            <div class="flex flex-wrap gap-3" role="group" aria-labelledby="rating-label">
                                @foreach ($ratings as $rating)
                                    <button type="button" wire:click="rate('{{ $rating->value }}')" wire:loading.attr="disabled"
                                            class="rounded border border-stone-300 bg-white px-5 py-3 font-medium hover:bg-stone-100 disabled:opacity-50">{{ $rating->label() }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($phase === 'feedback')
                        <p class="text-sm text-stone-600" data-due-on="{{ $feedback['dueOn'] }}">
                            {{ __('Next review: :date', ['date' => \Illuminate\Support\Carbon::parse($feedback['dueOn'])->isoFormat('dddd, D MMMM YYYY')]) }}
                        </p>
                        <div class="flex flex-wrap gap-3">
                            <button type="button" wire:click="next" autofocus
                                    class="rounded bg-stone-900 px-5 py-3 font-medium text-white hover:bg-stone-700">{{ __('Next card') }}</button>
                            @if ($explanation === null)
                                <button type="button" wire:click="why" wire:loading.attr="disabled" data-why
                                        class="rounded border border-stone-300 bg-white px-5 py-3 font-medium hover:bg-stone-100 disabled:opacity-50">{{ __('Why?') }}</button>
                            @endif
                        </div>

                        @error('why')
                            <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
                        @enderror

                        @if ($explanation !== null)
                            @include('livewire.reviews.why-panel', ['explanation' => $explanation['row'], 'source' => $explanation['source']])
                        @endif

                        @include('livewire.reviews.dispute-panel')
                    @endif
                @endif
            </div>
        </article>
    @endif
</section>
