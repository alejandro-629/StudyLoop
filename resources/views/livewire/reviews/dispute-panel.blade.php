{{-- "Dispute this card": the learner's objection goes to the cohort's
     TA queue; afterwards the learner sees its status and the decision. --}}
@if ($dispute !== null)
    <section aria-labelledby="dispute-heading" data-dispute="{{ $dispute->status->value }}"
             class="space-y-2 rounded-lg border border-stone-200 bg-stone-50 p-4 text-sm">
        <h2 id="dispute-heading" class="text-base font-medium">{{ __('Your dispute') }}</h2>
        <p>{{ $dispute->reason->label() }} · <span class="font-medium">{{ $dispute->status->label() }}</span></p>
        @if ($dispute->status === \App\Enums\DisputeStatus::Open)
            <p class="text-stone-600">{{ __('A teaching assistant will look at this card. Your answer has been counted as it was graded.') }}</p>
        @else
            <p>{{ $dispute->resolution?->label() }}</p>
            <p class="whitespace-pre-line text-stone-800" data-resolution-note>{{ $dispute->resolution_note }}</p>
        @endif
    </section>
@elseif (! $disputing)
    <button type="button" wire:click="startDispute" data-start-dispute
            class="text-sm font-medium text-stone-700 underline hover:text-stone-900">{{ __('Dispute this card') }}</button>
@else
    <form wire:submit="dispute" class="space-y-3 rounded-lg border border-stone-200 bg-white p-4" aria-labelledby="dispute-form-heading">
        <h2 id="dispute-form-heading" class="text-base font-medium">{{ __('Dispute this card') }}</h2>
        <fieldset class="space-y-2">
            <legend class="text-sm text-stone-700">{{ __('What is wrong with it?') }}</legend>
            @foreach ($disputeReasons as $reason)
                <label class="flex items-start gap-2 text-sm">
                    <input type="radio" name="dispute-reason" value="{{ $reason->value }}" wire:model="disputeReason" class="mt-1">
                    <span>{{ $reason->label() }}</span>
                </label>
            @endforeach
        </fieldset>
        @error('disputeReason')
            <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
        @enderror
        <label class="block text-sm">
            <span class="text-stone-700">{{ __('Note for the teaching assistant (needed for “Something else”)') }}</span>
            <textarea wire:model="disputeNote" rows="3" maxlength="{{ \App\Support\Disputes\DisputeText::MAX }}"
                      class="mt-1 w-full rounded border border-stone-300 px-3 py-2"></textarea>
        </label>
        @error('disputeNote')
            <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
        @enderror
        @error('dispute')
            <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
        @enderror
        <div class="flex gap-3">
            <button type="submit" wire:loading.attr="disabled"
                    class="rounded bg-stone-900 px-4 py-2 text-sm font-medium text-white hover:bg-stone-700 disabled:opacity-50">{{ __('Send dispute') }}</button>
            <button type="button" wire:click="cancelDispute"
                    class="rounded border border-stone-300 bg-white px-4 py-2 text-sm font-medium hover:bg-stone-100">{{ __('Cancel') }}</button>
        </div>
    </form>
@endif
