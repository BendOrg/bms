{{-- Previous and Next only, in the app's look (#227). --}}
@if ($paginator->hasPages())
    @php
        $box = 'inline-flex items-center justify-center rounded-lg border px-2.5 py-1 no-underline pointer-coarse:min-h-11';
        $link = $box.' border-bend-line bg-white text-bend-teal hover:bg-bend-teal-light hover:text-bend-teal-dark';
        $off = $box.' border-transparent text-bend-soft';
    @endphp
    <nav aria-label="Pages of results" class="flex items-center gap-2 text-sm print:hidden">
        @if ($paginator->onFirstPage())
            <span class="{{ $off }}" aria-disabled="true">Previous</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $link }}">Previous</a>
        @endif
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $link }}">Next</a>
        @else
            <span class="{{ $off }}" aria-disabled="true">Next</span>
        @endif
    </nav>
@endif
