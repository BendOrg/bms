{{-- Small grey column names on white, so the heading above a table carries the weight; zebra rows in light butter. Pass thead/tbody as the slot.
     Header cells get their scope here (#224): `col` in the thead, `row` elsewhere, unless the page sets one.
     An empty header cell (over a column of buttons) is named "Actions" for screen readers.
     The wrapper scrolls sideways on a narrow screen, so it can take focus and has a name: `label`, or "Table". --}}
@props(['label' => 'Table'])
@php
    $withScope = fn (string $html, string $scope) => preg_replace(
        ['/<th><\/th>/', '/<th(?=[\s>])(?![^>]*\bscope=)/'],
        ['<th><span class="sr-only">Actions</span></th>', '<th scope="'.$scope.'"'],
        $html,
    );
    $html = preg_replace_callback(
        '/(<thead\b.*?<\/thead>)|(<t(?:body|foot)\b.*?<\/t(?:body|foot)>)/s',
        fn (array $m) => $m[1] !== '' ? $withScope($m[1], 'col') : $withScope($m[2], 'row'),
        (string) $slot,
    );
@endphp
<div {{ $attributes->class(['overflow-x-auto rounded-xl border border-gray-200/70 bg-white focus-visible:outline-2 focus-visible:outline-bend-teal'])->merge(['role' => 'region', 'tabindex' => '0', 'aria-label' => $label]) }}>
    <table class="w-full border-collapse text-left text-sm [&_th]:border-b [&_th]:border-bend-line [&_th]:px-3 [&_th]:pt-2 [&_th]:pb-1 [&_th]:align-top [&_th]:text-xs [&_th]:font-medium [&_th]:uppercase [&_th]:tracking-wide [&_th]:text-bend-soft [&_td]:border-b [&_td]:border-bend-line [&_td]:px-3 [&_td]:py-2 [&_td]:align-top [&_tbody_tr:nth-child(even)_td]:bg-bend-zebra">{!! $html !!}</table>
</div>
