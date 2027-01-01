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
    {{-- Behind a button, like every form on these pages (#388). Names only: no contact details (#368). A refused role
         opens the pop-up again with what was chosen. --}}
    <x-dialog id="give-role" title="Give a role on {{ $group->label() }}" trigger="Give a role" button>
        <form method="POST" action="{{ route('groups.roles.store', $group->id, false) }}" class="flex flex-col gap-3">
            @csrf
            <input type="hidden" name="dialog" value="give-role">
            <x-field type="select" label="Give a role to" name="contact_id" required full :returned="old('dialog') === 'give-role'">
                <option value="">Choose a person</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected(old('dialog') === 'give-role' && (string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                @endforeach
            </x-field>
            <x-field type="select" label="Role" name="role" required full :returned="old('dialog') === 'give-role'">
                @foreach ($roleChoices as $choice)
                    <option value="{{ $choice->value }}" @selected(old('dialog') === 'give-role' && old('role') === $choice->value)>{{ $choice->label() }}</option>
                @endforeach
            </x-field>
            @if ($group->isCommittee())
                {{-- Only a representative speaks for anyone: the script shows these for that role alone, and sends them for no other. --}}
                <div class="flex flex-col gap-3" data-shown-when="role" data-shown-value="representative">
                <x-field type="select" label="Speaks for a group" name="represents_group_id" help="They join this group too, unless they are in it already" full :returned="old('dialog') === 'give-role'">
                    <option value="">No group</option>
                    @foreach ($representable as $target)
                        <option value="{{ $target->id }}" @selected(old('dialog') === 'give-role' && (string) old('represents_group_id') === (string) $target->id)>{{ $target->label() }}</option>
                    @endforeach
                </x-field>
                <x-field type="select" label="or an organisation" name="represents_contact_id" full :returned="old('dialog') === 'give-role'">
                    <option value="">No organisation</option>
                    @foreach ($organisations as $organisation)
                        <option value="{{ $organisation->id }}" @selected(old('dialog') === 'give-role' && (string) old('represents_contact_id') === (string) $organisation->id)>{{ $organisation->name }}</option>
                    @endforeach
                </x-field>
                </div>
            @endif
            <x-field type="date" label="From" name="from" optional help="Today if blank" full :returned="old('dialog') === 'give-role'" />
            <x-form-actions>
                <x-button size="sm">Give the role</x-button>
                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
            </x-form-actions>
        </form>
    </x-dialog>
@endif
