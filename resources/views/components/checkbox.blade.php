{{-- A checkbox (or with type="radio" a radio button) with its label text in the slot (#218). The `class` goes on
     the label (text-sm, font-semibold); every other attribute goes on the input. --}}
@props(['type' => 'checkbox'])
<label class="{{ \Illuminate\Support\Arr::toCssClasses(['flex items-center gap-2', $attributes->get('class')]) }}"><input type="{{ $type }}" {{ $attributes->except('class') }}> {{ $slot }}</label>
