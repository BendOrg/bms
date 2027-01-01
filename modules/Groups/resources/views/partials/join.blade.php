{{-- Where a person stands with one group: Join, or a member who may change their start day and leave (#460). Shared by
     the groups list, a group's page, Task lists and My details. $group; $join: GroupMemberships::joining();
     $person: someone the user looks after, or not set for the user. --}}
<div class="flex flex-wrap items-center gap-2">
    @if (! isset($join['memberships'][$group->id]))
        <form method="POST" action="{{ route('groups.join', $group->id, false) }}">
            @csrf
            @isset($person)<input type="hidden" name="person" value="{{ $person->id }}">@endisset
            <x-button size="sm">Join</x-button>
        </form>
    @else
        <span class="text-muted">Member since {{ $join['memberships'][$group->id]->from_date->format('j M Y') }}</span>
        @include('groups::partials.start-day', ['membership' => $join['memberships'][$group->id], 'group' => $group, 'who' => isset($person) ? $person->name : null, 'dialog' => 'start-day-'.$join['memberships'][$group->id]->id])
        @if (in_array($group->id, $join['roleGroups'], true))
            <span class="text-muted">{{ isset($person) ? $person->name.' has' : 'You have' }} a role here, so an officer ends that role before {{ isset($person) ? 'they' : 'you' }} can leave.</span>
        @else
            <form method="POST" action="{{ route('groups.leave', $group->id, false) }}">
                @csrf
                @isset($person)<input type="hidden" name="person" value="{{ $person->id }}">@endisset
                <x-button size="sm" variant="secondary">Leave</x-button>
            </form>
        @endif
    @endif
</div>
