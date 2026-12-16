{{-- Something that reads as a link (#218): with `href` a plain link, without it a button that looks like one
     (it opens a pop-up, folds sections, or sends a small form). Other attributes go on the element. --}}
@props(['href' => null, 'type' => 'button'])
@if ($href !== null)
<a {{ $attributes->merge(['href' => $href]) }}>{{ $slot }}</a>
@else
<button type="{{ $type }}" {{ $attributes->class(['cursor-pointer text-link underline hover:text-link-hover']) }}>{{ $slot }}</button>
@endif
