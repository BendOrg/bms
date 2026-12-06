{{-- Small grey column names on white, so the heading above a table carries the weight; zebra rows in light butter. Pass thead/tbody as the slot. --}}
<div {{ $attributes->class(['overflow-x-auto rounded-xl border border-gray-200/70 bg-white']) }}>
    <table class="w-full border-collapse text-left text-sm [&_th]:border-b [&_th]:border-bend-line [&_th]:px-3 [&_th]:pt-2 [&_th]:pb-1 [&_th]:align-top [&_th]:text-xs [&_th]:font-medium [&_th]:uppercase [&_th]:tracking-wide [&_th]:text-bend-soft [&_td]:border-b [&_td]:border-bend-line [&_td]:px-3 [&_td]:py-2 [&_td]:align-top [&_tbody_tr:nth-child(even)_td]:bg-bend-zebra">{{ $slot }}</table>
</div>
