@props(['quiet' => false])
{{-- Teal header row with white text, zebra rows in light butter. Pass thead/tbody as the slot.
     quiet: small grey column names on white, for tables whose columns explain themselves
     (the policy settings history) so the heading above the table stands out instead. --}}
@php
    $head = $quiet
        ? '[&_th]:border-b [&_th]:border-bend-line [&_th]:px-3 [&_th]:pt-2 [&_th]:pb-1 [&_th]:align-top [&_th]:text-xs [&_th]:font-medium [&_th]:uppercase [&_th]:tracking-wide [&_th]:text-bend-soft'
        : '[&_th]:bg-bend-teal [&_th]:px-3 [&_th]:py-2 [&_th]:align-top [&_th]:font-semibold [&_th]:text-white [&_th_a]:text-white';
@endphp
<div {{ $attributes->class(['overflow-x-auto rounded-xl border border-gray-200/70 bg-white']) }}>
    <table class="w-full border-collapse text-left text-sm {{ $head }} [&_td]:border-b [&_td]:border-bend-line [&_td]:px-3 [&_td]:py-2 [&_td]:align-top [&_tbody_tr:nth-child(even)_td]:bg-bend-zebra">{{ $slot }}</table>
</div>
