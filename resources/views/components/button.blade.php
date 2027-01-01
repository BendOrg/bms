{{-- A button, or with `href` a link that looks like one (#218). Variants: `primary` (default), `secondary`,
     `danger`, and `outline`, the quiet button of a page's toolbar (Print). Sizes: `md` (default), `sm`, and `lg`, the big button that
     adds another line to a form (#466); on a touch screen all are at least 44px high (#215). --}}
@props(['variant' => 'primary', 'size' => 'md', 'type' => 'submit', 'href' => null])
@php
    $styles = [
        'primary' => 'border-transparent border-b-primary-edge bg-primary bg-primary-fill bg-origin-border font-semibold text-primary-ink hover:bg-none',
        'secondary' => 'border-transparent border-b-secondary-edge bg-secondary bg-secondary-fill bg-origin-border font-semibold text-secondary-ink hover:bg-none',
        'danger' => 'border-transparent bg-danger font-semibold text-white hover:bg-danger-hover',
        'outline' => 'border-link text-link-hover hover:bg-surface',
    ][$variant] ?? throw new InvalidArgumentException("Unknown button variant '{$variant}'");
    $sizes = [
        'md' => 'px-3 py-1.5 text-sm',
        'sm' => 'px-2 py-1 text-sm',
        'lg' => 'px-4 py-3 text-base',
    ][$size] ?? throw new InvalidArgumentException("Unknown button size '{$size}'");
    $classes = $attributes->class(['inline-flex items-center justify-center rounded-lg border whitespace-nowrap cursor-pointer pointer-coarse:min-h-11 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus disabled:cursor-wait disabled:opacity-60', $sizes, $styles, 'no-underline' => $href !== null]);
@endphp
@if ($href !== null)
<a href="{{ $href }}" {{ $classes }}>{{ $slot }}</a>
@else
<button type="{{ $type }}" {{ $classes }}>{{ $slot }}</button>
@endif
