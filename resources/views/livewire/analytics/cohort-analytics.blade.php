@php
    use App\Support\Analytics\CohortAnalyticsReport as Report;
    use App\Support\Analytics\ItemStatisticsCalculator as Calculator;
    use App\Enums\ItemType;
    use App\Support\Items\ClozeText;

    $largest = max(1, ...array_column($bands, 'count'));
    $notes = [
        Calculator::NOTE_TOO_FEW_WITH_OTHER_ITEMS => __('Too few learners have answered other items.'),
        Calculator::NOTE_NO_VARIATION => __('Everyone got it right, or everyone got it wrong.'),
        Calculator::NOTE_EQUAL_OTHER_SCORES => __('Learners scored the same on the other items.'),
    ];
@endphp
<section aria-labelledby="analytics-heading" class="space-y-6">
    <div>
        <h1 id="analytics-heading" class="text-2xl font-semibold tracking-tight">{{ __('Analytics') }}</h1>
        <p class="text-stone-600">
            {{ $cohort->name }} ·
            @if ($computedThrough === null)
                {{ __('Not computed yet. Item statistics are rebuilt every night.') }}
            @else
                {{ __('Answers up to :time UTC', ['time' => $computedThrough->isoFormat('D MMM YYYY, HH:mm')]) }}
            @endif
        </p>
    </div>

    @if ($computedThrough !== null)
        <div class="rounded-lg border border-stone-200 bg-white p-4" data-summary>
            <h2 class="font-medium">{{ __('Summary') }}</h2>
            <p class="mt-1 text-sm text-stone-800">
                {{ trans_choice(':count item version has enough learners to show|:count item versions have enough learners to show', $shown) }}.
                @if ($suppressed > 0)
                    {{ trans_choice(':count is hidden because fewer than :minimum learners answered it|:count are hidden because fewer than :minimum learners answered them', $suppressed, ['minimum' => $minimumGroup]) }}.
                @endif
                @if ($medianDifficulty !== null)
                    {{ __('Median share correct on the first try: :median.', ['median' => Report::percent($medianDifficulty)]) }}
                @endif
                {{ trans_choice('{0} No item needs attention.|{1} :count item needs attention.|[2,*] :count items need attention.', $needsAttention) }}
            </p>
        </div>

        @if ($shown > 0)
            <figure class="rounded-lg border border-stone-200 bg-white p-4" aria-labelledby="difficulty-chart-caption">
                <figcaption id="difficulty-chart-caption" class="font-medium">{{ __('Items by share correct on the first try') }}</figcaption>
                <ul class="mt-3 space-y-2" data-difficulty-chart>
                    @foreach ($bands as $band)
                        <li class="grid grid-cols-[7rem_1fr_3rem] items-center gap-3 text-sm">
                            <span>{{ intdiv($band['from'], 10) }}–{{ intdiv($band['to'], 10) }} %</span>
                            <span class="h-3 rounded bg-stone-100" aria-hidden="true">
                                <span class="block h-3 rounded bg-stone-700" style="width: {{ intdiv(100 * $band['count'], $largest) }}%"></span>
                            </span>
                            <span>{{ trans_choice(':count item|:count items', $band['count']) }}</span>
                        </li>
                    @endforeach
                </ul>
            </figure>
        @endif

        <nav aria-label="{{ __('Item lists') }}" class="flex gap-4 text-sm">
            <a href="{{ route('analytics.index', ['cohort' => $cohort, 'show' => 'all']) }}" @if ($show === 'all') aria-current="page" @endif
               class="font-medium {{ $show === 'all' ? 'underline' : 'text-stone-600 hover:underline' }}">{{ __('All items') }}</a>
            <a href="{{ route('analytics.index', ['cohort' => $cohort, 'show' => 'attention']) }}" @if ($show === 'attention') aria-current="page" @endif
               class="font-medium {{ $show === 'attention' ? 'underline' : 'text-stone-600 hover:underline' }}">{{ __('Needs attention') }}</a>
        </nav>

        @if ($rows === [])
            <p class="rounded-lg border border-stone-200 bg-white p-6 text-sm text-stone-600">{{ __('No item needs attention.') }}</p>
        @else
            <div class="overflow-x-auto rounded-lg border border-stone-200 bg-white">
                <table class="w-full text-left text-sm">
                    <caption class="sr-only">{{ __('Item statistics') }}</caption>
                    <thead class="border-b border-stone-200 text-stone-600">
                        <tr>
                            <th scope="col" class="px-4 py-2 font-medium">{{ __('Item') }}</th>
                            <th scope="col" class="px-4 py-2 font-medium">{{ __('Learners') }}</th>
                            <th scope="col" class="px-4 py-2 font-medium">{{ __('Correct on first try') }}</th>
                            <th scope="col" class="px-4 py-2 font-medium">{{ __('Discrimination') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="stat-{{ $row->id }}" data-item-stat="{{ $row->item_id }}:{{ $row->item_version }}" class="border-b border-stone-100 align-top last:border-0">
                                <td class="px-4 py-2">
                                    @if ($row->item === null)
                                        {{ __('Deleted item') }}
                                    @else
                                        {{ $row->item->type === ItemType::Cloze ? ClozeText::masked($row->item->prompt) : $row->item->prompt }}
                                    @endif
                                    <span class="block text-xs text-stone-500">{{ __('Version :version', ['version' => $row->item_version]) }}</span>
                                </td>
                                @if ($row->suppressed)
                                    <td class="px-4 py-2" colspan="3" data-suppressed>{{ __('Hidden: fewer than :minimum learners', ['minimum' => $minimumGroup]) }}</td>
                                @else
                                    <td class="px-4 py-2">{{ $row->learners }}</td>
                                    <td class="px-4 py-2">{{ Report::percent((int) $row->difficulty_permille) }}</td>
                                    <td class="px-4 py-2">
                                        @if ($row->discrimination_milli === null)
                                            <span class="text-stone-600">{{ __('Not available') }}</span>
                                            <span class="block text-xs text-stone-500">{{ $notes[$row->discrimination_note] ?? '' }}</span>
                                        @else
                                            {{ Report::correlation($row->discrimination_milli) }}
                                            <span class="block text-xs {{ $row->discrimination_milli < 0 ? 'font-medium text-red-800' : 'text-stone-500' }}">{{ Report::discriminationLabel($row->discrimination_milli) }}</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</section>
