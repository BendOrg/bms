{{-- A person's focus groups and teams on My details: wait (and cancel), or leave (#369). Your own groups to join are on
     the groups list (#417); for someone you look after, every group is listed here with Ask to join, since the groups
     list asks only for the user. The committee is joined by holding a seat on it, so it is not offered.
     $groups: current groups with parent loaded; $memberOf: group ids they are in; $waiting: group id => request id; $roleGroups: group ids where they hold a role; $person; $isSelf.
     Its buttons are forms of their own, so it sits outside the details form. --}}
<x-fieldset legend="{{ $isSelf ? 'Your groups and requests' : 'Groups '.$person->name.' can join' }}" :box="false" :gap="2" :legend-class="$isSelf ? 'sr-only' : 'font-semibold text-heading'" class="text-sm">
    @forelse ($groups->reject(fn ($group) => $group->isCommittee() || ($isSelf && ! isset($waiting[$group->id]) && ! in_array($group->id, $memberOf, true))) as $group)
        <x-form-row tight>
            <span class="min-w-48">{{ $group->label() }}</span>
            @if (isset($waiting[$group->id]))
                <x-form-row as="form" tight method="POST" action="{{ route('groups.requests.cancel', $waiting[$group->id], false) }}">
                    @csrf
                    @unless ($isSelf)<input type="hidden" name="person" value="{{ $person->id }}">@endunless
                    <span class="text-muted">Waiting for a convenor</span>
                    <x-button size="sm" variant="secondary">Cancel the request</x-button>
                </x-form-row>
            @elseif (in_array($group->id, $memberOf, true))
                @if (in_array($group->id, $roleGroups, true))
                    <span class="text-muted">{{ $isSelf ? 'You have' : $person->name.' has' }} a role in this group, so {{ $isSelf ? 'you' : 'they' }} can’t leave it yet. Ask an officer to end the role first.</span>
                @else
                    <form method="POST" action="{{ route('groups.leave', $group->id, false) }}">
                        @csrf
                        @unless ($isSelf)<input type="hidden" name="person" value="{{ $person->id }}">@endunless
                        <x-button size="sm" variant="secondary">Leave</x-button>
                    </form>
                @endif
            @else
                <form method="POST" action="{{ route('groups.join', $group->id, false) }}">
                    @csrf
                    @unless ($isSelf)<input type="hidden" name="person" value="{{ $person->id }}">@endunless
                    <x-button size="sm">Ask to join</x-button>
                </form>
            @endif
        </x-form-row>
    @empty
        <span class="text-muted">{{ $isSelf ? "You're not in a group yet." : 'No groups are set up yet.' }}</span>
    @endforelse
    @if ($isSelf)
        <x-help>To join a group, find it on the groups list and ask there. A convenor of the group answers, and you get an email when they do. Leaving takes effect today.</x-help>
        @can('view-groups')<div><x-button variant="secondary" size="sm" :href="route('groups.index', [], false)">Find a group to join</x-button></div>@endcan
    @else
        <x-help>A convenor of the group answers a request, and you get an email when they do. Leaving takes effect today.</x-help>
    @endif
</x-fieldset>
