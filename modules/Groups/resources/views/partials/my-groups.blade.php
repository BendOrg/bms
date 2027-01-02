{{-- A person's focus groups and teams on My details, with their start day and Leave (#369, #460). One joins more on the
     groups list (#417); for someone you look after every group is listed here with Join, since the groups list joins only
     the user. The committee is joined by holding a seat on it, so it is not offered.
     $groups: current groups with parent loaded; $memberships: group id => membership; $roleGroups: group ids where they hold a role; $person; $isSelf.
     Its buttons are forms of their own, so it sits outside the details form. --}}
<x-fieldset legend="{{ $isSelf ? 'Your groups' : 'Groups '.$person->name.' can join' }}" :box="false" :gap="2" :legend-class="$isSelf ? 'sr-only' : 'font-semibold text-heading'" class="text-sm">
    @forelse ($groups->reject(fn ($group) => $group->isCommittee() || ($isSelf && ! isset($memberships[$group->id]))) as $group)
        {{-- A list of groups to join keeps its buttons in one column; a membership has more to show and wraps. --}}
        <div @class(['flex gap-2', 'flex-wrap items-end' => isset($memberships[$group->id]), 'items-center justify-between' => ! isset($memberships[$group->id]), 'border-b border-divider pb-2' => ! $isSelf])>
            <span class="{{ isset($memberships[$group->id]) ? 'min-w-48' : 'min-w-0' }}">{{ $group->label() }}</span>
            @include('groups::partials.join', ['group' => $group, 'join' => ['memberships' => $memberships, 'roleGroups' => $roleGroups], 'person' => $isSelf ? null : $person])
        </div>
    @empty
        <span class="text-muted">{{ $isSelf ? "You're not in a group yet." : 'No groups are set up yet.' }}</span>
    @endforelse
    <x-help>Anyone can join any group. Been a member for longer than BMS shows? Change the start day. Leaving takes effect today.</x-help>
    @if ($isSelf)
        @can('view-groups')<div><x-button variant="secondary" size="sm" :href="route('groups.index', [], false)">Find a group to join</x-button></div>@endcan
    @endif
</x-fieldset>
