{{-- Where to write to a person: their address for service, else the postal address (marked), else nothing. Needs $contact. --}}
@php($address = $contact->serviceAddress())
@if ($address === null)
    <span class="text-bend-soft">No address given</span>
@else
    {{ $address }}@unless ($contact->hasOwnServiceAddress()) <span class="text-sm text-bend-soft">(postal address)</span>@endunless
@endif
