{{-- A small icon drawn in the text colour (#218). It is decoration (aria-hidden); give the control around it its name.
     `chevron-down` folds a section open, `menu` is the phone menu's toggle; `plus`, `list`, `board`, `printer` and `person`
     mark the action tiles of the home page (#381, #396); `star` marks a task one has worked on (#472);
     `check` ticks off a line of the checklist (#475). --}}
@props(['name'])
@php
    $path = [
        'chevron-down' => 'M5.23 7.21a.75.75 0 011.06.02L10 11.06l3.71-3.83a.75.75 0 111.08 1.04l-4.25 4.39a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z',
        'plus' => 'M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z',
        'list' => 'M3 5a1 1 0 1 1 2 0a1 1 0 1 1-2 0ZM7.75 4.25h9a.75.75 0 0 1 0 1.5h-9a.75.75 0 0 1 0-1.5ZM3 10a1 1 0 1 1 2 0a1 1 0 1 1-2 0ZM7.75 9.25h9a.75.75 0 0 1 0 1.5h-9a.75.75 0 0 1 0-1.5ZM3 15a1 1 0 1 1 2 0a1 1 0 1 1-2 0ZM7.75 14.25h9a.75.75 0 0 1 0 1.5h-9a.75.75 0 0 1 0-1.5Z',
        'board' => 'M3 3h14v12H3V3Zm1.5 1.5v9h11v-9h-11ZM6.5 6.5h7V8h-7V6.5Zm0 3h5V11h-5V9.5ZM9.25 15h1.5v3h-1.5v-3Z',
        'printer' => 'M5.5 2h9v4.5h-9V2ZM3 7.5h14a1 1 0 0 1 1 1V14h-3.5v4h-9v-4H2V8.5a1 1 0 0 1 1-1ZM7 12.5v4h6v-4H7Z',
        'person' => 'M10 2a4 4 0 1 1 0 8a4 4 0 0 1 0-8ZM3 17.25C3 13.9 6.1 12 10 12s7 1.9 7 5.25a.75.75 0 0 1-.75.75H3.75a.75.75 0 0 1-.75-.75Z',
        'check' => 'M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0l-4.5-4.5a1 1 0 1 1 1.4-1.4l3.8 3.79 6.8-6.79a1 1 0 0 1 1.4 0Z',
        'star' => 'M10 1.5l2.63 5.33 5.87.85-4.25 4.15 1 5.85L10 14.92l-5.25 2.76 1-5.85L1.5 7.68l5.87-.85L10 1.5Z',
        'menu' => 'M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h14.5a.75.75 0 0 1 0 1.5H2.75a.75.75 0 0 1-.75-.75Z',
    ][$name] ?? throw new InvalidArgumentException("Unknown icon '{$name}'");
@endphp
<svg {{ $attributes }} viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="{{ $path }}" clip-rule="evenodd"/></svg>
