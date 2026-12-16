{{-- Page links in the app's look (#227): where we are, then Previous, the pages and Next. --}}
@if ($paginator->hasPages())
    @php
        $box = 'inline-flex min-w-9 items-center justify-center rounded-lg border px-2.5 py-1 no-underline pointer-coarse:min-h-11';
        $link = $box.' border-bend-line bg-white text-bend-teal hover:bg-bend-teal-light hover:text-bend-teal-dark';
        $off = $box.' border-transparent text-bend-soft';
    @endphp
    <nav aria-label="Pages of results" class="flex flex-wrap items-center justify-between gap-3 text-sm print:hidden">
        <p class="text-bend-soft">{{ $paginator->firstItem() }} to {{ $paginator->lastItem() }} of {{ $paginator->total() }}</p>
        <ul class="flex flex-wrap items-center gap-1">
            <li>
                @if ($paginator->onFirstPage())
                    <span class="{{ $off }}" aria-disabled="true">Previous</span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $link }}">Previous</a>
                @endif
            </li>
            @foreach ($elements as $element)
                @if (is_string($element))
                    <li><span class="{{ $off }}" aria-hidden="true">{{ $element }}</span></li>
                @else
                    @foreach ($element as $page => $url)
                        <li>
                            @if ($page == $paginator->currentPage())
                                <span aria-current="page" class="{{ $box }} border-bend-teal bg-bend-teal font-semibold text-white"><span class="sr-only">Page </span>{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" class="{{ $link }}"><span class="sr-only">Page </span>{{ $page }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
            @endforeach
            <li>
                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $link }}">Next</a>
                @else
                    <span class="{{ $off }}" aria-disabled="true">Next</span>
                @endif
            </li>
        </ul>
    </nav>
@endif
