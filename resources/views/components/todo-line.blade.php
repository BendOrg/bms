{{-- One thing a person has to do or wait for, on the You card of the home page (#396): a sentence that is a link. --}}
@props(['href'])
<li><x-link :href="$href" {{ $attributes }}>{{ $slot }}</x-link></li>
