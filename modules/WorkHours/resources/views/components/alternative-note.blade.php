{{-- What * stands for, wherever $charges has an amount in the alternative currency (#467). --}}
@props(['charges'])
@if ($charges->alternativeName !== null)
    <x-help {{ $attributes->class(['mb-4']) }}>* is an amount in {{ $charges->alternativeName }}, not in dollars.</x-help>
@endif
