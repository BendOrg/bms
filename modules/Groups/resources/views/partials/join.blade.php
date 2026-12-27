{{-- Where the user stands with one group on the groups list: ask to join, wait (and cancel), or a member (#417).
     $group; $join: ['memberOf' => ids, 'waiting' => group id => request id]. Leaving stays on My details. --}}
@if (isset($join['waiting'][$group->id]))
    <form method="POST" action="{{ route('groups.requests.cancel', $join['waiting'][$group->id], false) }}" class="flex flex-wrap items-center gap-2">
        @csrf
        <span class="text-muted">Waiting for a convenor</span>
        <x-button size="sm" variant="secondary">Cancel the request</x-button>
    </form>
@elseif (in_array($group->id, $join['memberOf'], true))
    <span class="text-muted">You're a member</span>
@else
    <form method="POST" action="{{ route('groups.join', $group->id, false) }}">
        @csrf
        <x-button size="sm">Ask to join</x-button>
    </form>
@endif
