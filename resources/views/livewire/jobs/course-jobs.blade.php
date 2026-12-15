<section aria-labelledby="jobs-heading" class="space-y-8" @if ($polling) wire:poll.5s @endif>
    <div>
        <h1 id="jobs-heading" class="text-2xl font-semibold tracking-tight">{{ __('Background jobs') }}</h1>
        <p class="text-stone-600">
            {{ $course->code }} · {{ $course->title }} ·
            <a href="{{ route('materials.index', $course) }}" class="font-medium hover:underline">{{ __('Materials') }}</a> ·
            <a href="{{ route('drafts.index', $course) }}" class="font-medium hover:underline">{{ __('AI drafts') }}</a>
        </p>
        <p class="mt-1 text-sm text-stone-600">
            {{ __('Uploads are parsed and AI drafts are written in the background. This page updates on its own while something is still in progress.') }}
        </p>
    </div>

    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4" data-test="job-counts">
        <div class="rounded-lg border border-stone-200 bg-white p-3">
            <dt class="text-stone-600">{{ __('Waiting') }}</dt>
            <dd class="text-xl font-semibold">{{ $counts['waiting'] }}</dd>
        </div>
        <div class="rounded-lg border border-stone-200 bg-white p-3">
            <dt class="text-stone-600">{{ __('Running') }}</dt>
            <dd class="text-xl font-semibold">{{ $counts['running'] }}</dd>
        </div>
        <div class="rounded-lg border border-stone-200 bg-white p-3">
            <dt class="text-stone-600">{{ __('Failed') }}</dt>
            <dd class="text-xl font-semibold">{{ $counts['failed'] }}</dd>
        </div>
        <div class="rounded-lg border border-stone-200 bg-white p-3">
            <dt class="text-stone-600">{{ __('Taking too long') }}</dt>
            <dd class="text-xl font-semibold">{{ $counts['stale'] }}</dd>
        </div>
    </dl>

    @if ($counts['stale'] > 0)
        <p role="alert" class="rounded border border-amber-300 bg-amber-50 px-4 py-2 text-sm text-amber-950">
            {{ trans_choice('One job has been waiting or running for more than :minutes minutes. The background workers may be stopped; ask your administrator to check them.|:count jobs have been waiting or running for more than :minutes minutes. The background workers may be stopped; ask your administrator to check them.', $counts['stale'], ['minutes' => $staleAfter]) }}
        </p>
    @endif

    @foreach ([
        ['id' => 'parsing', 'title' => __('Material parsing'), 'rows' => $parsing, 'subject' => __('Material'), 'empty' => __('No material uploaded yet.')],
        ['id' => 'drafting', 'title' => __('AI drafting'), 'rows' => $drafting, 'subject' => __('Section'), 'empty' => __('No AI drafts requested yet.')],
    ] as $group)
        <div class="space-y-2" data-test="jobs-{{ $group['id'] }}">
            <h2 id="jobs-{{ $group['id'] }}-heading" class="text-lg font-medium">{{ $group['title'] }}</h2>
            @if ($group['rows'] === [])
                <p class="text-sm text-stone-600">{{ $group['empty'] }}</p>
            @else
                <div class="overflow-x-auto rounded-lg border border-stone-200 bg-white">
                    <table class="w-full text-left text-sm" aria-labelledby="jobs-{{ $group['id'] }}-heading">
                        <thead class="bg-stone-50 text-stone-600">
                            <tr>
                                <th scope="col" class="px-3 py-2 font-medium">{{ $group['subject'] }}</th>
                                <th scope="col" class="px-3 py-2 font-medium">{{ __('Status') }}</th>
                                @if ($group['id'] === 'drafting')
                                    <th scope="col" class="px-3 py-2 font-medium">{{ __('Attempts') }}</th>
                                @endif
                                <th scope="col" class="px-3 py-2 font-medium">{{ __('Started') }}</th>
                                <th scope="col" class="px-3 py-2 font-medium">{{ __('Finished') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($group['rows'] as $row)
                                <tr data-state="{{ $row->state->value }}">
                                    <td class="px-3 py-2">
                                        @if ($row->url)
                                            <a href="{{ $row->url }}" class="font-medium hover:underline">{{ $row->subject }}</a>
                                        @else
                                            {{ $row->subject }}
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">
                                        <span @class([
                                            'rounded px-1.5 py-0.5 text-xs font-medium',
                                            'bg-stone-100 text-stone-800' => $row->state === \App\Support\Jobs\JobState::Waiting,
                                            'bg-sky-100 text-sky-900' => $row->state === \App\Support\Jobs\JobState::Running,
                                            'bg-emerald-100 text-emerald-900' => $row->state === \App\Support\Jobs\JobState::Done,
                                            'bg-red-100 text-red-900' => $row->state === \App\Support\Jobs\JobState::Failed,
                                        ])>{{ $row->stateLabel }}</span>
                                        @if ($row->outcome)
                                            <span class="text-stone-600">· {{ $row->outcome }}</span>
                                        @endif
                                        @if ($row->failure)
                                            <p class="mt-1 text-red-700">{{ $row->failure }}</p>
                                        @endif
                                        @if ($row->stale)
                                            <p class="mt-1 text-amber-800">{{ __('Taking longer than expected.') }}</p>
                                        @endif
                                    </td>
                                    @if ($group['id'] === 'drafting')
                                        <td class="px-3 py-2 tabular-nums">{{ $row->attempts }}</td>
                                    @endif
                                    <td class="px-3 py-2 whitespace-nowrap">
                                        @if ($row->queuedAt)
                                            <time datetime="{{ $row->queuedAt->toIso8601String() }}">{{ $row->queuedAt->diffForHumans() }}</time>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">
                                        @if ($row->finishedAt)
                                            <time datetime="{{ $row->finishedAt->toIso8601String() }}">{{ $row->finishedAt->diffForHumans() }}</time>
                                        @else
                                            <span class="text-stone-500">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endforeach
</section>
