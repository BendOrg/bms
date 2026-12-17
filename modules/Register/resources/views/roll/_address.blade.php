{{-- Where to write to a person: their address for service, else the postal address (marked), else where they live at Bend (marked), else nothing. Needs $contact and $bendHome. --}}
@php($address = $contact->serviceAddress())
@if ($address !== null)
    {{ $address }}@unless ($contact->hasOwnServiceAddress()) <x-help as="span">(postal address)</x-help>@endunless
@elseif ($bendHome ?? null)
    {{ $bendHome }} at Bend <x-help as="span">(where they live)</x-help>
@else
    <span class="text-muted">No address given</span>
@endif
