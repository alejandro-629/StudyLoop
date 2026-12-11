<section aria-labelledby="deck-heading" class="space-y-6">
    <div>
        <h1 id="deck-heading" class="text-2xl font-semibold tracking-tight">{{ $deck->title }}</h1>
        <p class="text-stone-600">
            {{ $cohort->name }} ·
            <a href="{{ route('decks.index', $cohort) }}" class="font-medium hover:underline">{{ __('All decks') }}</a> ·
            <a href="{{ route('items.index', $deck->course_id) }}" class="font-medium hover:underline">{{ __('Item bank') }}</a>
        </p>
    </div>

    @if ($notice !== null)
        <p role="status" class="rounded border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-900">{{ $notice }}</p>
    @endif
    @error('publish')
        <p role="alert" class="rounded border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-900">{{ $message }}</p>
    @enderror
    @error('items')
        <p role="alert" class="rounded border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-900">{{ $message }}</p>
    @enderror

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-lg font-medium">{{ __('In this deck (:count)', ['count' => $ordered->count()]) }}</h2>
                @if ($dirty)
                    <span class="text-sm text-amber-800">{{ __('Unsaved changes') }}</span>
                @endif
            </div>

            @if ($ordered->isEmpty())
                <p class="text-sm text-stone-600">{{ __('No items yet. Add some from the item bank.') }}</p>
            @else
                <ol class="divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white">
                    @foreach ($ordered as $position => $item)
                        <li wire:key="chosen-{{ $item->id }}" class="space-y-1 p-3 text-sm">
                            <p class="break-words"><span class="text-stone-500">{{ $position + 1 }}.</span> {{ \Illuminate\Support\Str::limit($item->prompt, 140) }}</p>
                            <p class="text-stone-600">
                                {{ $item->type->label() }} · {{ $item->status->label() }} · {{ __('version :n', ['n' => $item->version]) }}
                                @if (isset($publishedItemVersions[$item->id]) && $publishedItemVersions[$item->id] !== $item->version)
                                    · <span class="text-amber-800">{{ __('changed since the last publish') }}</span>
                                @elseif (! isset($publishedItemVersions[$item->id]) && $versions->isNotEmpty())
                                    · <span class="text-amber-800">{{ __('not in the published version') }}</span>
                                @endif
                            </p>
                            @if (isset($problems[$item->id]))
                                <p class="font-medium text-red-700" data-problem="{{ $problems[$item->id] }}">
                                    {{ match ($problems[$item->id]) {
                                        'retired' => __('Retired — remove it from the deck.'),
                                        'awaiting_review' => __('It is an AI draft still waiting for an instructor decision.'),
                                        'source_changed' => __('Its source passage changed — edit the item to cite the current text.'),
                                        default => __('Its answer key is incomplete — edit the item.'),
                                    } }}
                                </p>
                            @endif
                            <div class="flex gap-3">
                                <button type="button" wire:click="move({{ $item->id }}, -1)" @disabled($position === 0) class="hover:underline disabled:opacity-40"
                                        aria-label="{{ __('Move item :n up', ['n' => $position + 1]) }}">{{ __('Up') }}</button>
                                <button type="button" wire:click="move({{ $item->id }}, 1)" @disabled($position === $ordered->count() - 1) class="hover:underline disabled:opacity-40"
                                        aria-label="{{ __('Move item :n down', ['n' => $position + 1]) }}">{{ __('Down') }}</button>
                                <button type="button" wire:click="remove({{ $item->id }})" class="text-red-700 hover:underline"
                                        aria-label="{{ __('Remove item :n', ['n' => $position + 1]) }}">{{ __('Remove') }}</button>
                                @if (! $item->isRetired())
                                    <a href="{{ route('items.edit', [$deck->course_id, $item]) }}" class="hover:underline">{{ __('Edit') }}</a>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif

            <div class="flex flex-wrap gap-3">
                <button type="button" wire:click="save" class="rounded border border-stone-300 bg-white px-4 py-2 font-medium" @disabled(! $dirty)>{{ __('Save list') }}</button>
                <button type="button" wire:click="publish" class="rounded bg-stone-900 px-4 py-2 font-medium text-white hover:bg-stone-700">{{ __('Publish new version') }}</button>
            </div>
        </div>

        <div class="space-y-3">
            <h2 class="text-lg font-medium">{{ __('Add from the item bank') }}</h2>
            <label for="item-search" class="sr-only">{{ __('Search prompts') }}</label>
            <input id="item-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search prompts') }}"
                   class="w-full rounded border border-stone-300 px-3 py-2 text-sm">
            @if ($available->isEmpty())
                <p class="text-sm text-stone-600">{{ __('No more items to add.') }}</p>
            @else
                <ul class="divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white">
                    @foreach ($available as $item)
                        <li wire:key="available-{{ $item->id }}" class="flex items-start justify-between gap-3 p-3 text-sm">
                            <div class="min-w-0">
                                <p class="break-words">{{ \Illuminate\Support\Str::limit($item->prompt, 120) }}</p>
                                <p class="text-stone-600">{{ $item->type->label() }} · {{ $item->status->label() }}</p>
                            </div>
                            <button type="button" wire:click="add({{ $item->id }})" class="shrink-0 font-medium hover:underline"
                                    aria-label="{{ __('Add: :prompt', ['prompt' => \Illuminate\Support\Str::limit($item->prompt, 60)]) }}">{{ __('Add') }}</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <div class="space-y-2">
        <h2 class="text-lg font-medium">{{ __('Published versions') }}</h2>
        @if ($versions->isEmpty())
            <p class="text-sm text-stone-600">{{ __('Not published yet. Learners do not see this deck.') }}</p>
        @else
            <ul class="divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white text-sm">
                @foreach ($versions as $version)
                    <li class="flex flex-wrap justify-between gap-2 p-3">
                        <span>{{ __('Version :version', ['version' => $version->version]) }} · {{ trans_choice(':count item|:count items', $version->item_count) }}</span>
                        <span class="text-stone-600">{{ $version->published_at->toDateTimeString() }} UTC · <code>{{ substr($version->content_sha256, 0, 12) }}</code></span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
