{{-- A pie of how one whole splits, beside its legend (#415). `slices` come ready from App\View\PieChart, which
     works out the shares, colours and outlines; `unit` follows each figure (" h"). Each slice names itself on
     hover, and the legend gives every name, figure and share in text, so no reader has to tell colours apart. --}}
@props(['slices', 'label', 'unit' => ''])
<figure {{ $attributes->class(['flex flex-wrap items-center gap-6 break-inside-avoid']) }}>
    <svg viewBox="0 0 100 100" class="size-48 flex-none" role="img" aria-label="{{ $label }}">
        @foreach ($slices as $slice)
            @if ($slice['path'] === null)
                <circle cx="50" cy="50" r="45" fill="{{ $slice['colour'] }}"><title>{{ $slice['label'] }}: @number($slice['value']){{ $unit }} ({{ $slice['percent'] }}%)</title></circle>
            @else
                <path d="{{ $slice['path'] }}" fill="{{ $slice['colour'] }}" stroke="white" stroke-width="1" stroke-linejoin="round" class="hover:opacity-80"><title>{{ $slice['label'] }}: @number($slice['value']){{ $unit }} ({{ $slice['percent'] }}%)</title></path>
            @endif
        @endforeach
    </svg>
    <figcaption>
        <span class="sr-only">{{ $label }}</span>
        <ul class="flex flex-col gap-1 text-sm">
            @foreach ($slices as $slice)
                <li class="flex items-center gap-2">
                    <svg viewBox="0 0 10 10" class="size-3 flex-none" aria-hidden="true"><rect width="10" height="10" rx="2" fill="{{ $slice['colour'] }}" /></svg>
                    <span>{{ $slice['label'] }}</span>
                    <span class="ml-auto pl-4 tabular-nums">@number($slice['value']){{ $unit }}</span>
                    <span class="w-10 text-right text-muted tabular-nums">{{ $slice['percent'] }}%</span>
                </li>
            @endforeach
        </ul>
    </figcaption>
</figure>
