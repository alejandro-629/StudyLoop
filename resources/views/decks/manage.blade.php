<x-layouts.app :title="__('Decks')">
    <section aria-labelledby="decks-heading" class="space-y-8">
        <div>
            <h1 id="decks-heading" class="text-2xl font-semibold tracking-tight">{{ __('Decks') }}</h1>
            <p class="text-stone-600">
                {{ $cohort->course->code }} · {{ $cohort->name }} ·
                <a href="{{ route('items.index', $cohort->course) }}" class="font-medium hover:underline">{{ __('Item bank') }}</a>
            </p>
        </div>

        <form method="POST" action="{{ route('decks.store', $cohort) }}" class="flex flex-wrap items-end gap-3 rounded-lg border border-stone-200 bg-white p-4">
            @csrf
            <div class="grow space-y-1">
                <label for="title" class="block text-sm font-medium">{{ __('New deck title') }}</label>
                <input id="title" name="title" type="text" maxlength="120" required value="{{ old('title') }}"
                       @error('title') aria-invalid="true" aria-describedby="title-error" @enderror
                       class="w-full rounded border border-stone-300 px-3 py-2">
                @error('title') <p id="title-error" class="text-sm text-red-700">{{ $message }}</p> @enderror
            </div>
            <button type="submit" class="rounded bg-stone-900 px-4 py-2 font-medium text-white hover:bg-stone-700">{{ __('Create deck') }}</button>
        </form>

        @if ($decks->isEmpty())
            <p class="text-sm text-stone-600">{{ __('No decks yet.') }}</p>
        @else
            <ul class="divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white">
                @foreach ($decks as $deck)
                    <li class="flex flex-wrap items-center justify-between gap-3 p-4">
                        <div>
                            <p class="font-medium">{{ $deck->title }}</p>
                            <p class="text-sm text-stone-600">
                                {{ trans_choice(':count item|:count items', $deck->items_count) }} ·
                                @if ($deck->latestVersion === null)
                                    {{ __('never published') }}
                                @else
                                    {{ __('version :version published :date', ['version' => $deck->latestVersion->version, 'date' => $deck->latestVersion->published_at->toDateString()]) }}
                                @endif
                            </p>
                        </div>
                        <a href="{{ route('decks.show', [$cohort, $deck]) }}" class="text-sm font-medium hover:underline">{{ __('Open builder') }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
