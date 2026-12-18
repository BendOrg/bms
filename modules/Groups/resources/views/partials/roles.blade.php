{{-- Who holds the group's roles besides the seats (the convenors of a focus group or team, the representatives of the CC), and the form that gives one (#368). --}}
@props(['group', 'others', 'canManageRoles' => false, 'roleChoices', 'people', 'organisations', 'representable'])
<x-section-heading id="roles-heading">{{ $group->isCommittee() ? 'Representatives' : 'Convenors' }}</x-section-heading>
@if ($others->isEmpty())
    <x-help class="mb-3">{{ $group->isCommittee() ? 'No representatives.' : 'Nobody convenes this group.' }}</x-help>
@else
    <x-table class="mb-3" labelledby="roles-heading">
        <thead><tr><th>Name</th>@if ($group->isCommittee())<th>Represents</th>@endif<th>Since</th>@if ($canManageRoles)<th></th>@endif</tr></thead>
        <tbody>
            @foreach ($others as $role)
                <tr>
                    <td>{{ $role->contact->name }}</td>
                    @if ($group->isCommittee())<td>{{ $role->representsGroup?->label() ?? $role->representsContact?->name }}</td>@endif
                    <td>{{ $role->from_date->format('j M Y') }}@if ($role->until_date !== null), until {{ $role->until_date->format('j M Y') }}@endif</td>
                    @if ($canManageRoles)<td>@include('groups::partials.end-role', ['role' => $role])</td>@endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
@if ($canManageRoles)
    {{-- Names only: no contact details (#368). :error="null" on the fields the member form shares: errors show at the top. --}}
    <x-form-row as="form" tight method="POST" action="{{ route('groups.roles.store', $group->id, false) }}" class="mb-2">
        @csrf
        <x-field type="select" label="Give a role to" name="contact_id" required :error="null" :old="false">
            <option value="">Choose a person</option>
            @foreach ($people as $person)
                <option value="{{ $person->id }}">{{ $person->name }}</option>
            @endforeach
        </x-field>
        <x-field type="select" label="Role" name="role" required :error="null" :old="false">
            @foreach ($roleChoices as $choice)
                <option value="{{ $choice->value }}">{{ $choice->label() }}</option>
            @endforeach
        </x-field>
        @if ($group->isCommittee())
            <x-field type="select" label="Speaks for a group" name="represents_group_id" help="A representative only" :error="null" :old="false">
                <option value="">No group</option>
                @foreach ($representable as $target)
                    <option value="{{ $target->id }}">{{ $target->label() }}</option>
                @endforeach
            </x-field>
            <x-field type="select" label="or an organisation" name="represents_contact_id" :error="null" :old="false">
                <option value="">No organisation</option>
                @foreach ($organisations as $organisation)
                    <option value="{{ $organisation->id }}">{{ $organisation->name }}</option>
                @endforeach
            </x-field>
        @endif
        <x-field type="date" label="From" name="from" optional help="Today if blank" :error="null" :old="false" />
        <x-button size="sm">Give the role</x-button>
    </x-form-row>
@endif
