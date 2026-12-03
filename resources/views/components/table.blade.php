{{-- Teal header row with white text, zebra rows in light butter. Pass thead/tbody as the slot. --}}
<div {{ $attributes->class(['overflow-x-auto rounded-xl border border-gray-200/70 bg-white']) }}>
    <table class="w-full border-collapse text-left text-sm [&_th]:bg-bend-teal [&_th]:px-3 [&_th]:py-2 [&_th]:align-top [&_th]:font-semibold [&_th]:text-white [&_th_a]:text-white [&_td]:border-b [&_td]:border-bend-line [&_td]:px-3 [&_td]:py-2 [&_td]:align-top [&_tbody_tr:nth-child(even)_td]:bg-bend-zebra">{{ $slot }}</table>
</div>
