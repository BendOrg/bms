{{-- An uploaded photo or scan (#452): a small thumbnail that opens the whole picture in a pop-up. `alt` says what it
     shows and titles the pop-up; `id` names the pop-up. The large picture loads when the pop-up opens. A browser cannot
     draw every upload (an iPhone's HEIC): pass `:viewable="false"` and the page offers a button that opens the file. --}}
@props(['id', 'src', 'alt', 'viewable' => true])
@if ($viewable)
    <button type="button" data-dialog-open="{{ $id }}" {{ $attributes->class(['block cursor-zoom-in rounded border border-border bg-surface p-0.5 hover:border-heading focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus print:hidden']) }}>
        <img src="{{ $src }}" alt="{{ $alt }}, open it larger" loading="lazy" class="size-20 rounded object-cover">
    </button>
    <dialog id="{{ $id }}" aria-labelledby="{{ $id }}-title" class="m-auto w-full max-w-3xl rounded-lg border border-border bg-surface p-5 text-left backdrop:bg-black/40">
        <x-card-title id="{{ $id }}-title" class="mb-3">{{ $alt }}</x-card-title>
        <img src="{{ $src }}" alt="{{ $alt }}" loading="lazy" class="mx-auto max-h-[70vh] max-w-full rounded object-contain">
        <x-form-actions class="mt-4">
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Close</x-button>
        </x-form-actions>
    </dialog>
@else
    <x-button variant="secondary" size="sm" href="{{ $src }}" target="_blank" rel="noopener">Open the photo</x-button>
@endif
