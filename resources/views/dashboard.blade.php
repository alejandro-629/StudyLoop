<x-layouts.app :title="__('My cohorts')">
    <section aria-labelledby="cohorts-heading" class="space-y-6">
        <div>
            <h1 id="cohorts-heading" class="text-2xl font-semibold tracking-tight">{{ __('My cohorts') }}</h1>
            @if ($organization !== null)
                <p class="text-stone-600">{{ $organization->name }}</p>
            @endif
        </div>

        @if ($cohorts->isEmpty())
            <p class="text-stone-600">{{ __('You are not in any cohort yet. Open the invitation link from your instructor to join one.') }}</p>
        @else
            <ul class="space-y-3">
                @foreach ($cohorts as $cohort)
                    <li class="flex items-center justify-between rounded-lg border border-stone-200 bg-white p-4">
                        <div>
                            <p class="font-medium">{{ $cohort->course->code }} · {{ $cohort->course->title }}</p>
                            <p class="text-sm text-stone-600">
                                {{ $cohort->name }} · {{ $cohort->course->organization->name }} · {{ $cohort->enrollment->role->label() }}
                            </p>
                        </div>
                        <div class="flex gap-4">
                            @can('viewMaterials', $cohort->course)
                                <a href="{{ route('materials.index', $cohort->course) }}" class="text-sm font-medium hover:underline">{{ __('Materials') }}</a>
                            @endcan
                            @can('viewItems', $cohort->course)
                                <a href="{{ route('items.index', $cohort->course) }}" class="text-sm font-medium hover:underline">{{ __('Items') }}</a>
                            @endcan
                            @can('viewPublishedDecks', $cohort)
                                <a href="{{ route('decks.index', $cohort) }}" class="text-sm font-medium hover:underline">{{ __('Decks') }}</a>
                            @endcan
                            @can('review', $cohort)
                                <a href="{{ route('reviews.session', $cohort) }}" class="text-sm font-medium hover:underline">{{ __('Review') }}</a>
                            @endcan
                            @can('resolveDisputes', $cohort)
                                <a href="{{ route('disputes.index', $cohort) }}" class="text-sm font-medium hover:underline">{{ __('Disputes') }}</a>
                            @endcan
                            @can('viewAnalytics', $cohort)
                                <a href="{{ route('analytics.index', $cohort) }}" class="text-sm font-medium hover:underline">{{ __('Analytics') }}</a>
                            @endcan
                            @can('manageInvitations', $cohort)
                                <a href="{{ route('cohorts.invitations.index', $cohort) }}" class="text-sm font-medium hover:underline">{{ __('Invitations') }}</a>
                            @endcan
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
