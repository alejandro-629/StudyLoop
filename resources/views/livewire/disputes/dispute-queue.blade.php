<section aria-labelledby="disputes-heading" class="space-y-6">
    <div>
        <h1 id="disputes-heading" class="text-2xl font-semibold tracking-tight">{{ __('Disputes') }}</h1>
        <p class="text-stone-600">
            {{ $cohort->name }} ·
            {{ trans_choice(':count open dispute|:count open disputes', $openCount) }}
        </p>
    </div>

    <nav aria-label="{{ __('Dispute lists') }}" class="flex gap-4 text-sm">
        <a href="{{ route('disputes.index', ['cohort' => $cohort, 'show' => 'open']) }}" @if ($show === 'open') aria-current="page" @endif
           class="font-medium {{ $show === 'open' ? 'underline' : 'text-stone-600 hover:underline' }}">{{ __('Open') }}</a>
        <a href="{{ route('disputes.index', ['cohort' => $cohort, 'show' => 'decided']) }}" @if ($show === 'decided') aria-current="page" @endif
           class="font-medium {{ $show === 'decided' ? 'underline' : 'text-stone-600 hover:underline' }}">{{ __('Decided') }}</a>
    </nav>

    @if ($notice !== null)
        <p role="status" class="rounded border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-900">{{ $notice }}</p>
    @endif

    @if ($rows === [])
        <p class="rounded-lg border border-stone-200 bg-white p-6 text-sm text-stone-600">
            {{ $show === 'open' ? __('No open disputes. Learners can dispute a card after answering it.') : __('No decisions yet.') }}
        </p>
    @else
        <ul class="space-y-4">
            @foreach ($rows as ['dispute' => $dispute, 'card' => $card])
                <li wire:key="dispute-{{ $dispute->id }}" data-dispute-row="{{ $dispute->id }}"
                    class="space-y-3 rounded-lg border border-stone-200 bg-white p-4">
                    <p class="text-sm text-stone-600">
                        {{ $dispute->learner?->name ?? __('Former learner') }} ·
                        {{ $dispute->created_at->isoFormat('D MMM YYYY, HH:mm') }} UTC ·
                        {{ $dispute->reason->label() }}
                    </p>

                    @if ($card === null)
                        <p class="text-sm text-stone-600">{{ __('The deck version this card was shown in is no longer available.') }}</p>
                    @else
                        <div class="space-y-1">
                            <p class="font-medium">{{ $card['prompt'] }}</p>
                            @if ($card['choices'] !== null)
                                <ul class="list-inside list-disc text-sm text-stone-700">
                                    @foreach ($card['choices'] as $choiceText)
                                        <li>{{ $choiceText }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            <p class="text-sm">{{ __('Answer key: :key', ['key' => implode(' · ', $card['key'])]) }}</p>
                            @if ($card['answer'] !== null)
                                <p class="text-sm" data-learner-answer>{{ __('Learner answered: :answer', ['answer' => $card['answer'] === '' ? __('(blank)') : $card['answer']]) }}</p>
                            @endif
                        </div>
                    @endif

                    @if ($dispute->note !== null)
                        <blockquote class="whitespace-pre-line border-l-4 border-stone-300 pl-3 text-sm text-stone-800" data-learner-note>{{ $dispute->note }}</blockquote>
                    @endif

                    @if ($dispute->item?->isRetired() && $dispute->status === \App\Enums\DisputeStatus::Open)
                        <p class="text-sm text-amber-800">{{ __('This card has already been retired.') }}</p>
                    @endif

                    @if ($dispute->status !== \App\Enums\DisputeStatus::Open)
                        <p class="text-sm"><span class="font-medium">{{ $dispute->resolution?->label() }}</span>
                            · {{ $dispute->resolver?->name ?? __('Former staff member') }}
                            · {{ $dispute->resolved_at?->isoFormat('D MMM YYYY, HH:mm') }} UTC</p>
                        <p class="whitespace-pre-line text-sm text-stone-800">{{ $dispute->resolution_note }}</p>
                    @elseif ($deciding === $dispute->id)
                        <form wire:submit="resolve" class="space-y-3">
                            <fieldset class="space-y-2">
                                <legend class="text-sm text-stone-700">{{ __('Decision') }}</legend>
                                @foreach ($resolutions as $option)
                                    <label class="flex items-start gap-2 text-sm">
                                        <input type="radio" name="resolution" value="{{ $option->value }}" wire:model="resolution" class="mt-1">
                                        <span>{{ $option->label() }}</span>
                                    </label>
                                @endforeach
                            </fieldset>
                            @error('resolution')
                                <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
                            @enderror
                            <label class="block text-sm">
                                <span class="text-stone-700">{{ __('Note for the learner') }}</span>
                                <textarea wire:model="resolutionNote" rows="3" maxlength="{{ \App\Support\Disputes\DisputeText::MAX }}"
                                          class="mt-1 w-full rounded border border-stone-300 px-3 py-2"></textarea>
                            </label>
                            @error('resolutionNote')
                                <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
                            @enderror
                            <div class="flex gap-3">
                                <button type="submit" wire:loading.attr="disabled"
                                        class="rounded bg-stone-900 px-4 py-2 text-sm font-medium text-white hover:bg-stone-700 disabled:opacity-50">{{ __('Save decision') }}</button>
                                <button type="button" wire:click="cancel"
                                        class="rounded border border-stone-300 bg-white px-4 py-2 text-sm font-medium hover:bg-stone-100">{{ __('Cancel') }}</button>
                            </div>
                        </form>
                    @else
                        <button type="button" wire:click="decide({{ $dispute->id }})"
                                class="rounded border border-stone-300 bg-white px-4 py-2 text-sm font-medium hover:bg-stone-100">{{ __('Decide') }}</button>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
