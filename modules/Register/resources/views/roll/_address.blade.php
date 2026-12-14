{{-- Where to write to a person: their address for service, else the postal address (marked), else where they live at Bend (marked), else nothing. Needs $contact and $bendHome. --}}
@php($address = $contact->serviceAddress())
@if ($address !== null)
    {{ $address }}@unless ($contact->hasOwnServiceAddress()) <span class="text-sm text-bend-soft">(postal address)</span>@endunless
@elseif ($bendHome ?? null)
    {{ $bendHome }} at Bend <span class="text-sm text-bend-soft">(where they live)</span>
@else
    <span class="text-bend-soft">No address given</span>
@endif
