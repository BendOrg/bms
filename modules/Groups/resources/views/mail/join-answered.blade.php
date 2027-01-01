<x-bend-mail :name="$name">
@if ($accepted)
{{ $who }} {{ $who === 'You' ? 'are' : 'is' }} now in {{ $groupName }}.

<x-mail::button :url="$url">
Open the group
</x-mail::button>
@else
The request to join {{ $groupName }} was not accepted.

@if ($note !== null && $note !== '')
The reason given: {{ $note }}
@endif
@endif
</x-bend-mail>
