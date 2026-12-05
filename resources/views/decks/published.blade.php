<x-layouts.app :title="__('Decks')">
    <section aria-labelledby="decks-heading" class="space-y-6">
        <div>
            <h1 id="decks-heading" class="text-2xl font-semibold tracking-tight">{{ __('Decks') }}</h1>
            <p class="text-stone-600">{{ $cohort->course->code }} · {{ $cohort->name }}</p>
        </div>

        @can('review', $cohort)
            @if ($versions->isNotEmpty())
                <a href="{{ route('reviews.session', $cohort) }}"
                   class="inline-block rounded bg-stone-900 px-5 py-3 font-medium text-white hover:bg-stone-700">{{ __('Start today’s review') }}</a>
            @endif
        @endcan

        @forelse ($versions as $version)
            <article class="space-y-3 rounded-lg border border-stone-200 bg-white p-4" aria-labelledby="deck-{{ $version->deck_id }}">
                <div>
                    <h2 id="deck-{{ $version->deck_id }}" class="text-lg font-medium">{{ $version->deck->title }}</h2>
                    <p class="text-sm text-stone-600">
                        {{ __('Version :version', ['version' => $version->version]) }} ·
                        {{ trans_choice(':count item|:count items', $version->item_count) }}
                    </p>
                </div>
                {{-- Learner view: prompts and choices only, gaps masked, no answer keys. --}}
                <ol class="list-decimal space-y-2 pl-6 text-sm">
                    @foreach ($version->itemsForLearner() as $item)
                        <li>
                            <p>{{ $item['prompt'] }}</p>
                            @if ($item['choices'] !== null)
                                <ul class="mt-1 list-[lower-alpha] pl-6 text-stone-700">
                                    @foreach ($item['choices'] as $choice)
                                        <li>{{ $choice }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </article>
        @empty
            <p class="text-sm text-stone-600">{{ __('No deck has been published for this cohort yet.') }}</p>
        @endforelse
    </section>
</x-layouts.app>
