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
            {{-- Leaving gives up the role too, so a pop-up says so first (#460). --}}
            <x-dialog id="leave-{{ $join['memberships'][$group->id]->id }}" title="Leave {{ $group->label() }}?" trigger="Leave" button>
                <form method="POST" action="{{ route('groups.leave', $group->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    @isset($person)<input type="hidden" name="person" value="{{ $person->id }}">@endisset
                    <p>{{ isset($person) ? $person->name.' is' : 'You are' }} its convenor. Leaving ends that today too.</p>
                    <x-form-actions>
                        <x-button size="sm">Leave the group</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        @else
            <form method="POST" action="{{ route('groups.leave', $group->id, false) }}">
                @csrf
                @isset($person)<input type="hidden" name="person" value="{{ $person->id }}">@endisset
                <x-button size="sm" variant="secondary">Leave</x-button>
            </form>
        @endif
    @endif
</div>
