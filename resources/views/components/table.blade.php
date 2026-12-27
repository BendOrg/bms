{{-- Small grey column names on white, so the heading above a table carries the weight; zebra rows in light butter
     (the data-table utility in app.css). Pass thead/tbody (and a tfoot for a total line) as the slot.
     `size="lg"` makes the whole table larger, for the dashboards (#228); `caption` adds a caption above it.
     The page's classes go on the wrapper (a width, a margin).
     Header cells get their scope here (#224): `col` in the thead, `row` elsewhere, unless the page sets one.
     An empty header cell (over a column of buttons) is named "Actions" for screen readers.
     The wrapper is positioned, so that it also clips the screen-reader-only names of empty header cells.
     The wrapper scrolls sideways on a narrow screen, so it is a named region that can take focus (#332). Its name is
     the heading above it (`labelledby`, the heading's id), else the caption, else `label`; a table without one is
     refused. resources/ts/tables.ts takes it out of the tab order while it fits and needs no scrolling. --}}
@props(['label' => null, 'labelledby' => null, 'size' => 'sm', 'caption' => null])
@php
    $name = $labelledby !== null ? ['aria-labelledby' => $labelledby] : ['aria-label' => $caption ?? $label];
    in_array(null, $name, true) && throw new InvalidArgumentException('A table needs a name: labelledby (its heading), a caption or a label (#332)');
    $withScope = fn (string $html, string $scope) => preg_replace(
        ['/<th><\/th>/', '/<th(?=[\s>])(?![^>]*\bscope=)/'],
        ['<th><span class="sr-only">Actions</span></th>', '<th scope="'.$scope.'"'],
        $html,
    );
    in_array($size, ['sm', 'lg'], true) || throw new InvalidArgumentException("Unknown table size '{$size}'");
    $html = preg_replace_callback(
        '/(<thead\b.*?<\/thead>)|(<t(?:body|foot)\b.*?<\/t(?:body|foot)>)/s',
        fn (array $m) => $m[1] !== '' ? $withScope($m[1], 'col') : $withScope($m[2], 'row'),
        (string) $slot,
    );
@endphp
<div {{ $attributes->class(['relative overflow-x-auto rounded-xl border border-border/70 bg-surface focus-visible:outline-2 focus-visible:outline-focus'])->merge(['role' => 'region', 'tabindex' => '0', 'data-table-scroll' => true] + $name) }}>
    <table @class(['data-table', 'data-table-lg' => $size === 'lg'])>@if ($caption !== null)<caption class="px-3 pt-2 text-left font-semibold text-heading">{{ $caption }}</caption>@endif{!! $html !!}</table>
</div>
