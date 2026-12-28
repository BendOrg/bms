{{-- A big coloured link to something a person can do next, with an icon and a line saying what it is for (#381).
     `tone` is one of the Bend tones, `icon` a name <x-icon> knows; the slot is the title, `note` the line below. --}}
@props(['href', 'tone' => 'teal', 'icon', 'note' => null])
<a href="{{ $href }}" {{ $attributes->class(['flex flex-col gap-2 rounded-xl border border-transparent px-3 py-3 no-underline shadow-sm hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus', \App\View\Tone::action($tone)['box']]) }}>
    <span class="flex size-9 items-center justify-center rounded-full text-white {{ \App\View\Tone::action($tone)['badge'] }}"><x-icon :name="$icon" class="size-5" /></span>
    <span class="font-semibold">{{ $slot }}</span>
    @if ($note !== null)<span class="text-sm">{{ $note }}</span>@endif
</a>
