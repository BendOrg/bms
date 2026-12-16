{{-- What a list or table says when it has nothing to show (#218). In a table pass `colspan`: it is then a row.
     `size="base"` keeps the page's text size (the dashboards). --}}
@props(['colspan' => null, 'size' => 'sm'])
@php
    $text = [
        'sm' => 'text-sm',
        'base' => '',
    ][$size] ?? throw new InvalidArgumentException("Unknown empty size '{$size}'");
@endphp
@if ($colspan !== null)
<tr><td colspan="{{ $colspan }}" {{ $attributes->class(['text-muted']) }}>{{ $slot }}</td></tr>
@else
<p {{ $attributes->class([$text, 'text-muted']) }}>{{ $slot }}</p>
@endif
