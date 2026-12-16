{{-- A small icon drawn in the text colour (#218). It is decoration (aria-hidden); give the control around it its name.
     `chevron-down` folds a section open, `menu` is the phone menu's toggle. --}}
@props(['name'])
@php
    $path = [
        'chevron-down' => 'M5.23 7.21a.75.75 0 011.06.02L10 11.06l3.71-3.83a.75.75 0 111.08 1.04l-4.25 4.39a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z',
        'menu' => 'M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h14.5a.75.75 0 0 1 0 1.5H2.75a.75.75 0 0 1-.75-.75Z',
    ][$name] ?? throw new InvalidArgumentException("Unknown icon '{$name}'");
@endphp
<svg {{ $attributes }} viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="{{ $path }}" clip-rule="evenodd"/></svg>
