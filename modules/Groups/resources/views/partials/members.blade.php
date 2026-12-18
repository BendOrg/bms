{{-- A group's current members, for those who may see them, with ending or withdrawing a membership and adding a person for those who manage them (#368). --}}
@props(['group', 'memberships', 'held', 'canManageMembers' => false, 'canManageRoles' => false, 'people', 'requests' => collect()])
@if ($canManageMembers && $requests->isNotEmpty())
    <x-section-heading id="requests-heading">Asking to join</x-section-heading>
    <x-table class="mb-3" labelledby="requests-heading">
        <thead><tr><th>Name</th><th>Asked</th><th></th></tr></thead>
        <tbody>
            @foreach ($requests as $request)
                <tr>
                    <td>{{ $request->contact->name }}</td>
                    <td>{{ $request->created_at->format('j M Y') }}</td>
                    <td>
                        <x-form-row tight>
                            <x-form-row as="form" tight method="POST" action="{{ route('groups.requests.accept', $request->id, false) }}">
                                @csrf
                                <x-field type="date" name="from" optional label="From" help="Today if blank" :error="null" :old="false" aria-label="Start day for {{ $request->contact->name }}" />
                                <x-button size="sm">Accept</x-button>
                            </x-form-row>
                            <x-form-row as="form" tight method="POST" action="{{ route('groups.requests.refuse', $request->id, false) }}">
                                @csrf
                                <x-field name="note" personal-note label="Why not" required maxlength="500" :error="null" :old="false" aria-label="Reason for refusing {{ $request->contact->name }}" />
                                <x-button size="sm" variant="secondary">Refuse</x-button>
                            </x-form-row>
                        </x-form-row>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
<x-section-heading id="members-heading">Members</x-section-heading>
@if ($memberships->isEmpty())
    <x-help class="mb-3">Nobody belongs to this group yet. People ask to join on their own details.</x-help>
@else
    <x-table class="mb-3" labelledby="members-heading">
        <thead><tr><th>Name</th><th>Roles</th><th>Since</th>@if ($canManageMembers)<th></th>@endif</tr></thead>
        <tbody>
            @foreach ($memberships as $membership)
                <tr>
                    <td>{{ $membership->contact->name }}</td>
                    <td>
                        @forelse ($held->where('contact_id', $membership->contact_id) as $role)
                            <x-badge kind="signed">{{ strtolower($role->role->label()) }}</x-badge>
                        @empty
                            member
                        @endforelse
                    </td>
                    <td>{{ $membership->from_date->format('j M Y') }}@if ($membership->until_date !== null), until {{ $membership->until_date->format('j M Y') }}@endif</td>
                    @if ($canManageMembers)
                        {{-- A role holder's membership is ended by whoever manages roles, which ends the roles with it; one
                             with a last day has ended already. One entered by mistake is withdrawn, once its roles are. --}}
                        <td>
                        @if ($membership->until_date === null)
                            @if ($canManageRoles || $held->where('contact_id', $membership->contact_id)->isEmpty())
                                {{-- :error="null": a refused date's error shows at the top of the page (#215). --}}
                                <x-form-row as="form" tight method="POST" action="{{ route('groups.members.end', $membership->id, false) }}">
                                    @csrf
                                    <x-field type="date" name="until" optional label="Last day" :error="null" :old="false" aria-label="Last day of {{ $membership->contact->name }}" />
                                    <x-button size="sm" variant="secondary">End membership</x-button>
                                </x-form-row>
                            @else
                                <span class="text-muted">Holds a role: end it first.</span>
                            @endif
                        @endif
                        @if ($held->where('contact_id', $membership->contact_id)->isEmpty())
                            @include('groups::partials.withdraw', ['action' => route('groups.memberships.withdraw', $membership->id, false), 'what' => 'the membership of '.$membership->contact->name])
                        @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
@if ($canManageMembers)
    <x-form-row as="form" tight method="POST" action="{{ route('groups.members.store', $group->id, false) }}">
        @csrf
        <x-field type="select" label="Add a member" name="contact_id" required :error="null" :old="false">
            <option value="">Choose a person</option>
            @foreach ($people as $person)
                <option value="{{ $person->id }}">{{ $person->name }}</option>
            @endforeach
        </x-field>
        <x-field type="date" label="From" name="from" optional help="Today if blank" :error="null" :old="false" />
        <x-button size="sm">Add the member</x-button>
    </x-form-row>
@endif
