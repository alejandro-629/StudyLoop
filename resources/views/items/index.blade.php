<x-layouts.app :title="__('Item bank')">
    <section aria-labelledby="items-heading" class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 id="items-heading" class="text-2xl font-semibold tracking-tight">{{ __('Item bank') }}</h1>
                <p class="text-stone-600">{{ $course->code }} · {{ $course->title }}</p>
            </div>
            <div class="flex items-center gap-3">
                <a href="{{ route('drafts.index', $course) }}" class="text-sm font-medium hover:underline">{{ __('AI drafts') }}</a>
                @can('manageItems', $course)
                    <a href="{{ route('items.create', $course) }}" class="rounded bg-stone-900 px-4 py-2 text-sm font-medium text-white hover:bg-stone-700">{{ __('New item') }}</a>
                @endcan
            </div>
        </div>

        <form method="GET" action="{{ route('items.index', $course) }}" class="flex flex-wrap items-end gap-4 text-sm">
            <div class="space-y-1">
                <label for="filter-status" class="block font-medium">{{ __('Status') }}</label>
                <select id="filter-status" name="status" class="rounded border border-stone-300 px-2 py-1">
                    <option value="">{{ __('Any') }}</option>
                    @foreach (\App\Enums\ItemStatus::cases() as $option)
                        <option value="{{ $option->value }}" @selected($status === $option)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="space-y-1">
                <label for="filter-type" class="block font-medium">{{ __('Type') }}</label>
                <select id="filter-type" name="type" class="rounded border border-stone-300 px-2 py-1">
                    <option value="">{{ __('Any') }}</option>
                    @foreach (\App\Enums\ItemType::cases() as $option)
                        <option value="{{ $option->value }}" @selected($type === $option)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rounded border border-stone-300 bg-white px-3 py-1 font-medium">{{ __('Filter') }}</button>
        </form>

        @if ($items->isEmpty())
            <p class="text-sm text-stone-600">{{ __('No items match.') }}</p>
        @else
            <ul class="divide-y divide-stone-100 rounded-lg border border-stone-200 bg-white">
                @foreach ($items as $item)
                    <li class="flex flex-wrap items-start justify-between gap-3 p-4">
                        <div class="min-w-0 space-y-1">
                            <p class="break-words">{{ \Illuminate\Support\Str::limit($item->prompt, 160) }}</p>
                            <p class="text-sm text-stone-600">
                                {{ $item->type->label() }} · {{ $item->status->label() }} · {{ __('version :n', ['n' => $item->version]) }}
                                @if ($item->sourceSection !== null)
                                    · {{ __('cites “:section”', ['section' => $item->sourceSection->heading ?? __('Section :n', ['n' => $item->sourceSection->position])]) }}
                                @endif
                            </p>
                        </div>
                        @can('manageItems', $course)
                            @unless ($item->isRetired())
                                <a href="{{ route('items.edit', [$course, $item]) }}" class="text-sm font-medium hover:underline">{{ __('Edit') }}</a>
                            @endunless
                        @endcan
                    </li>
                @endforeach
            </ul>
            {{ $items->links() }}
        @endif
    </section>
</x-layouts.app>
