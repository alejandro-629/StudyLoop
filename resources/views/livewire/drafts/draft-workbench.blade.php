<section aria-labelledby="drafts-heading" class="space-y-6"
         @if ($polling) wire:poll.5s @endif
         x-data="draftLive({ channel: @js($liveChannel), me: @js(auth()->id()) })"
         x-on:keydown.window="
            if ($event.metaKey || $event.ctrlKey || $event.altKey || ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) return;
            if ($event.key === 'j') { $event.preventDefault(); $wire.selectNext(1); }
            if ($event.key === 'k') { $event.preventDefault(); $wire.selectNext(-1); }
            @if ($canDecide && $selected?->status === \App\Enums\DraftStatus::Pending)
                if ($event.key === 'a') { $event.preventDefault(); $wire.accept(); }
                if ($event.key === 'r') { $event.preventDefault(); document.getElementById('reason')?.focus(); }
            @endif
         ">
    <div>
        <h1 id="drafts-heading" class="text-2xl font-semibold tracking-tight">{{ __('AI drafts') }}</h1>
        <p class="text-stone-600">
            {{ $course->code }} · {{ $course->title }} ·
            <a href="{{ route('items.index', $course) }}" class="font-medium hover:underline">{{ __('Item bank') }}</a> ·
            <a href="{{ route('jobs.index', $course) }}" class="font-medium hover:underline">{{ __('Background jobs') }}</a>
        </p>
        <p class="mt-1 text-sm text-stone-600">
            {{ __('Drafts are proposals written by a model from one section of your material. They never reach learners unless you accept them and publish a deck.') }}
        </p>
        <p class="mt-2 text-sm text-stone-600" data-test="live-status" x-cloak x-show="live" role="status">
            <span class="mr-1 inline-block size-2 rounded-full bg-emerald-600" aria-hidden="true"></span>
            <span x-show="reviewers.length === 0">{{ __('Live: no one else is reviewing this course right now.') }}</span>
            <span x-show="reviewers.length > 0">{{ __('Live: also reviewing') }} <span x-text="reviewers.map((reviewer) => reviewer.name).join(', ')"></span></span>
        </p>
    </div>

    @if ($notice)
        <p role="status" class="rounded border border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-950">{{ $notice }}</p>
    @endif

    @if ($canDecide)
        <form wire:submit="requestDrafts" class="flex flex-wrap items-end gap-4 rounded-lg border border-stone-200 bg-white p-4 text-sm" novalidate>
            <div class="min-w-64 flex-1 space-y-1">
                <label for="section_id" class="block font-medium">{{ __('Draft from section') }}</label>
                <select id="section_id" wire:model="section_id" class="w-full rounded border border-stone-300 px-2 py-1.5"
                        @error('section_id') aria-invalid="true" @enderror>
                    <option value="">{{ __('Choose a section') }}</option>
                    @foreach ($sectionGroups as $group)
                        <optgroup label="{{ $group['label'] }}">
                            @foreach ($group['sections'] as $section)
                                <option value="{{ $section['id'] }}">{{ $section['label'] }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @error('section_id') <p class="text-red-700">{{ $message }}</p> @enderror
            </div>
            <fieldset class="space-y-1">
                <legend class="font-medium">{{ __('Types') }}</legend>
                <div class="flex gap-3">
                    @foreach ($itemTypes as $option)
                        <label class="flex items-center gap-1">
                            <input type="checkbox" value="{{ $option->value }}" wire:model="types"> {{ $option->label() }}
                        </label>
                    @endforeach
                </div>
                @error('types') <p class="text-red-700">{{ $message }}</p> @enderror
            </fieldset>
            <div class="space-y-1">
                <label for="count" class="block font-medium">{{ __('How many') }}</label>
                <input id="count" type="number" min="1" max="{{ config('studyloop.ai.max_drafts_per_request') }}" wire:model="count"
                       class="w-20 rounded border border-stone-300 px-2 py-1.5">
                @error('count') <p class="text-red-700">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="rounded bg-stone-900 px-4 py-2 font-medium text-white hover:bg-stone-700">{{ __('Draft items') }}</button>
            <p class="w-full text-xs text-stone-600" data-test="token-budget">
                {{ __('AI tokens used this month: :used of :limit (resets :date, UTC).', [
                    'used' => number_format($budget['used']),
                    'limit' => number_format($budget['limit']),
                    'date' => $budget['resets'],
                ]) }}
            </p>
            @error('budget') <p role="alert" class="w-full text-red-700">{{ $message }}</p> @enderror
        </form>
    @endif

    @if ($runs->isNotEmpty())
        <div class="rounded-lg border border-stone-200 bg-white p-4 text-sm">
            <h2 class="mb-2 font-medium">{{ __('Recent drafting requests') }}</h2>
            <ul class="space-y-1">
                @foreach ($runs as $run)
                    <li wire:key="run-{{ $run->id }}">
                        <span class="font-medium">{{ $run->sourceSection?->heading ?? __('Section') }}</span>
                        · {{ $run->status->label() }}
                        @if ($run->status === \App\Enums\DraftRunStatus::Completed)
                            · {{ trans_choice(':count draft to review|:count drafts to review', $run->valid_count) }}
                            @if ($run->invalid_count > 0) · {{ trans_choice(':count refused by validation|:count refused by validation', $run->invalid_count) }} @endif
                        @elseif ($run->failure_reason !== null)
                            · <span class="text-red-800">{{ $run->failure_reason->label() }}</span>
                        @endif
                        <span class="font-mono text-xs text-stone-500">· {{ $run->model ?? $run->provider }} · {{ $run->prompt_version }}
                            @if ($run->model_ms !== null)
                                · {{ trans_choice(':count token|:count tokens', (int) $run->input_tokens_used + (int) $run->output_tokens_used) }}
                                · {{ __(':seconds s', ['seconds' => number_format(((int) $run->model_ms) / 1000, 1)]) }}
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <nav aria-label="{{ __('Draft status') }}" class="flex flex-wrap gap-2 text-sm">
        @foreach ($statuses as $status)
            <button type="button" wire:click="$set('filter', '{{ $status->value }}')"
                    @if ($filter === $status->value) aria-current="true" @endif
                    class="rounded border px-2 py-1 {{ $filter === $status->value ? 'border-stone-900 bg-stone-900 text-white' : 'border-stone-300 bg-white hover:bg-stone-100' }}">
                {{ $status->label() }} ({{ $counts[$status->value] ?? 0 }})
            </button>
        @endforeach
    </nav>

    @if ($drafts->isEmpty())
        <p class="text-sm text-stone-600">{{ __('No drafts here.') }}</p>
    @else
        <div class="grid gap-6 lg:grid-cols-[14rem_1fr]">
            <ol class="space-y-1 text-sm" aria-label="{{ __('Drafts') }}">
                @foreach ($drafts as $draft)
                    <li wire:key="draft-{{ $draft->id }}">
                        <button type="button" wire:click="select({{ $draft->id }})"
                                @if ($draft->id === $selected?->id) aria-current="true" @endif
                                class="w-full rounded px-2 py-1 text-left {{ $draft->id === $selected?->id ? 'bg-amber-100 font-medium' : 'hover:bg-stone-100' }}">
                            #{{ $draft->id }} · {{ $draft->type?->label() ?? __('Unknown type') }}
                        </button>
                    </li>
                @endforeach
            </ol>

            @if ($selected)
                <div class="grid gap-4 md:grid-cols-2">
                    <article class="rounded-lg border border-stone-200 bg-white p-4" aria-labelledby="source-heading">
                        <h2 id="source-heading" class="mb-2 font-medium">{{ $source['heading'] ?? __('Source section') }}</h2>
                        @if ($source === null)
                            <p class="text-sm text-red-800">{{ __('The source section is gone.') }}</p>
                        @else
                            @unless ($source['intact'])
                                <p role="alert" class="mb-2 rounded border border-red-200 bg-red-50 px-3 py-1 text-sm text-red-900">{{ __('The cited passage no longer matches the drafted text.') }}</p>
                            @endunless
                            <div class="whitespace-pre-wrap break-words text-sm leading-relaxed">@foreach ($source['segments'] as $segment)@php($tag = $segment['highlighted'] ? 'mark' : 'span')<{{ $tag }} @class(['bg-amber-200' => $segment['highlighted']])>{{ $segment['text'] }}</{{ $tag }}>@endforeach</div>
                        @endif
                        <p class="mt-3 font-mono text-xs text-stone-500">{{ $selected->model }} · {{ $selected->prompt_version }}</p>
                    </article>

                    <div class="space-y-4 rounded-lg border border-stone-200 bg-white p-4 text-sm">
                        <p class="font-medium">{{ $selected->type?->label() ?? __('Unknown type') }} · {{ $selected->status->label() }}</p>

                        @if ($selected->status === \App\Enums\DraftStatus::Invalid)
                            <ul class="list-disc space-y-1 pl-5 text-red-900">
                                @foreach ($selected->problems ?? [] as $problem)
                                    <li><span class="font-mono text-xs">{{ $problem['rule'] }}</span> — {{ $problem['message'] }}</li>
                                @endforeach
                            </ul>
                        @elseif ($selected->status === \App\Enums\DraftStatus::Rejected)
                            <p>{{ __('Rejected: :reason', ['reason' => $selected->reason_code?->label()]) }} @if ($selected->reason_note) — {{ $selected->reason_note }} @endif</p>
                        @elseif ($selected->status === \App\Enums\DraftStatus::Accepted && $selected->item_id)
                            <p>{{ $selected->edited ? __('Accepted with edits as item #:id.', ['id' => $selected->item_id]) : __('Accepted as item #:id.', ['id' => $selected->item_id]) }}</p>
                        @endif

                        @php($editable = $canDecide && $selected->status === \App\Enums\DraftStatus::Pending)
                        <div class="space-y-1">
                            <label for="draft-prompt" class="block font-medium">{{ __('Prompt') }}</label>
                            <textarea id="draft-prompt" wire:model="prompt" rows="3" @disabled(! $editable)
                                      class="w-full rounded border border-stone-300 px-2 py-1.5"></textarea>
                            @error('prompt') <p class="text-red-700">{{ $message }}</p> @enderror
                        </div>

                        @if ($selected->type === \App\Enums\ItemType::MultipleChoice)
                            <fieldset class="space-y-1">
                                <legend class="font-medium">{{ __('Choices — the marked one is correct') }}</legend>
                                @foreach ($choices as $index => $choice)
                                    <div wire:key="draft-choice-{{ $index }}" class="flex items-center gap-2">
                                        <input type="radio" value="{{ $index }}" wire:model="correct_choice" @disabled(! $editable)
                                               aria-label="{{ __('Choice :n is correct', ['n' => $index + 1]) }}">
                                        <input type="text" wire:model="choices.{{ $index }}" @disabled(! $editable)
                                               aria-label="{{ __('Choice :n', ['n' => $index + 1]) }}"
                                               class="w-full rounded border border-stone-300 px-2 py-1">
                                    </div>
                                    @error('choices.'.$index) <p class="text-red-700">{{ $message }}</p> @enderror
                                @endforeach
                                @if ($editable && count($choices) < 6)
                                    <button type="button" wire:click="addChoice" class="font-medium hover:underline">{{ __('Add choice') }}</button>
                                @endif
                                @error('choices') <p class="text-red-700">{{ $message }}</p> @enderror
                                @error('correct_choice') <p class="text-red-700">{{ $message }}</p> @enderror
                            </fieldset>
                        @elseif ($selected->type === \App\Enums\ItemType::ShortAnswer)
                            <fieldset class="space-y-1">
                                <legend class="font-medium">{{ __('Accepted answers') }}</legend>
                                @foreach ($accepted_answers as $index => $answer)
                                    <input wire:key="draft-answer-{{ $index }}" type="text" wire:model="accepted_answers.{{ $index }}" @disabled(! $editable)
                                           aria-label="{{ __('Accepted answer :n', ['n' => $index + 1]) }}"
                                           class="w-full rounded border border-stone-300 px-2 py-1">
                                    @error('accepted_answers.'.$index) <p class="text-red-700">{{ $message }}</p> @enderror
                                @endforeach
                                @if ($editable && count($accepted_answers) < 10)
                                    <button type="button" wire:click="addAnswer" class="font-medium hover:underline">{{ __('Add answer') }}</button>
                                @endif
                                @error('accepted_answers') <p class="text-red-700">{{ $message }}</p> @enderror
                            </fieldset>
                        @endif
                        @error('source') <p class="text-red-700">{{ $message }}</p> @enderror

                        <p x-cloak x-show="viewing({{ $selected->id }}).length > 0" role="status" data-test="co-reviewer"
                           class="rounded border border-amber-200 bg-amber-50 px-3 py-1 text-amber-950">
                            <span x-text="viewing({{ $selected->id }}).map((reviewer) => reviewer.name).join(', ')"></span>
                            {{ __('also has this draft open. Only the first decision counts.') }}
                        </p>

                        @if ($editable)
                            <div class="flex flex-wrap items-end gap-3 border-t border-stone-100 pt-3">
                                <button type="button" wire:click="accept" class="rounded bg-emerald-700 px-3 py-1.5 font-medium text-white hover:bg-emerald-600">
                                    {{ __('Accept') }} <kbd class="ml-1 text-xs opacity-80">A</kbd>
                                </button>
                                <div class="space-y-1">
                                    <label for="reason" class="block font-medium">{{ __('Reject because') }} <kbd class="text-xs text-stone-500">R</kbd></label>
                                    <select id="reason" wire:model="reason" class="rounded border border-stone-300 px-2 py-1">
                                        <option value="">{{ __('Choose a reason') }}</option>
                                        @foreach ($reasons as $option)
                                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="min-w-40 flex-1 space-y-1">
                                    <label for="note" class="block font-medium">{{ __('Note (optional)') }}</label>
                                    <input id="note" type="text" maxlength="500" wire:model="note" class="w-full rounded border border-stone-300 px-2 py-1">
                                </div>
                                <button type="button" wire:click="reject" class="rounded border border-red-300 bg-white px-3 py-1.5 font-medium text-red-800 hover:bg-red-50">{{ __('Reject') }}</button>
                            </div>
                            @error('reason') <p class="text-red-700">{{ $message }}</p> @enderror
                            @error('note') <p class="text-red-700">{{ $message }}</p> @enderror
                            <p class="text-xs text-stone-500">{{ __('Keys: J / K next and previous draft, A accept, R choose a reject reason.') }}</p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    @endif
</section>
