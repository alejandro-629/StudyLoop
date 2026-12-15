{{-- "Why?" panel: an AI-written explanation, always shown with the passage
     it quotes from the learner's own course material, or the fallback. --}}
@php($status = $explanation->status)
<section aria-labelledby="why-heading" data-explanation="{{ $status->value }}"
         class="space-y-3 rounded-lg border border-stone-200 bg-stone-50 p-4"
         @if ($status === \App\Enums\ExplanationStatus::Pending) wire:poll.2s @endif>
    <h2 id="why-heading" class="text-base font-medium">{{ __('Why?') }}</h2>

    @if ($status === \App\Enums\ExplanationStatus::Pending)
        <p class="text-sm text-stone-600">{{ __('Preparing an explanation from your course material…') }}</p>
    @elseif ($status === \App\Enums\ExplanationStatus::Ready)
        <p class="inline-block rounded bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-900" data-ai-label>
            {{ __('AI-written explanation · checked against your course material') }}
        </p>
        <p>{{ $explanation->explanation }}</p>
        <figure class="space-y-1">
            <blockquote class="border-l-4 border-stone-400 pl-3 text-stone-800" data-quote>{{ $explanation->quote }}</blockquote>
            @if ($source !== null)
                <figcaption class="text-sm text-stone-600">{{ __('From your course material: :source', ['source' => $source]) }}</figcaption>
            @endif
        </figure>
    @elseif ($status === \App\Enums\ExplanationStatus::NotCovered)
        <p data-not-covered>{{ __("This isn't covered in your course material; ask your instructor.") }}</p>
    @else
        <p class="text-sm text-stone-700" data-explanation-failed>
            {{ $explanation->failure_reason?->isRetryable()
                ? __('An explanation is not available right now. Try again later, or ask your instructor.')
                : __("An explanation is not available for this card; ask your instructor.") }}
        </p>
        @if ($explanation->canRetry())
            <button type="button" wire:click="why" wire:loading.attr="disabled"
                    class="rounded border border-stone-300 bg-white px-4 py-2 text-sm font-medium hover:bg-stone-100 disabled:opacity-50">{{ __('Try again') }}</button>
        @endif
    @endif
</section>
