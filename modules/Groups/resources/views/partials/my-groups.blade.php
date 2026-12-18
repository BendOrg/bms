{{-- A person's focus groups and teams on My details: ask to join, wait (and cancel), or leave (#369). The committee is joined by holding a seat on it, so it is not offered.
     $groups: current groups with parent loaded; $memberOf: group ids they are in; $waiting: group id => request id; $roleGroups: group ids where they hold a role; $person; $isSelf.
     Its buttons are forms of their own, so it sits outside the details form. --}}
<x-fieldset legend="{{ $isSelf ? 'Groups you can join' : 'Groups '.$person->name.' can join' }}" :box="false" :gap="2" legend-class="font-semibold text-heading" class="text-sm">
    @forelse ($groups->reject(fn ($group) => $group->isCommittee()) as $group)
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
                    <span class="text-muted">Holds a role here: someone who manages roles ends it first.</span>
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
        <span class="text-muted">No groups are set up yet.</span>
    @endforelse
    <x-help>A convenor of the group answers a request, and you get an email when they do. Leaving takes effect today.</x-help>
</x-fieldset>
