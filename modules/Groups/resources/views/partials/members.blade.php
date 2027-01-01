{{-- A group's current members, for those who may see them, with ending or withdrawing a membership and adding a person for those who manage them (#368). --}}
@props(['group', 'memberships', 'held', 'canManageMembers' => false, 'canManageRoles' => false, 'people', 'requests' => collect(), 'viewerId' => null, 'acceptsOwn' => false])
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
                        @if ($request->contact_id === $viewerId && ! $acceptsOwn)
                            <span class="text-muted">Someone else answers your own request. You can cancel it on My details.</span>
                        @else
                        <x-form-row tight>
                            <x-dialog id="accept-request-{{ $request->id }}" title="Accept {{ $request->contact->name }}'s request" trigger="Accept" button>
                                <form method="POST" action="{{ route('groups.requests.accept', $request->id, false) }}" class="flex flex-col gap-3">
                                    @csrf
                                    <input type="hidden" name="dialog" value="accept-request-{{ $request->id }}">
                                    <x-field type="date" name="from" optional label="Start day" help="Today if blank" full :returned="old('dialog') === 'accept-request-'.$request->id" />
                                    <x-form-actions>
                                        <x-button size="sm">Accept</x-button>
                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                    </x-form-actions>
                                </form>
                            </x-dialog>
                            @unless ($request->contact_id === $viewerId)
                            <x-dialog id="refuse-request-{{ $request->id }}" title="Refuse {{ $request->contact->name }}'s request" trigger="Refuse" button>
                                <form method="POST" action="{{ route('groups.requests.refuse', $request->id, false) }}" class="flex flex-col gap-3">
                                    @csrf
                                    <input type="hidden" name="dialog" value="refuse-request-{{ $request->id }}">
                                    <x-field name="note" personal-note label="Why not" required maxlength="500" full :returned="old('dialog') === 'refuse-request-'.$request->id" />
                                    <x-form-actions>
                                        <x-button size="sm">Refuse</x-button>
                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                    </x-form-actions>
                                </form>
                            </x-dialog>
                            @endunless
                        </x-form-row>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
<x-section-heading id="members-heading">Members</x-section-heading>
@if ($canManageMembers)
    <div class="mb-3 flex flex-wrap gap-2">
        <x-dialog id="add-member" title="Add a member" trigger="Add a member" button>
            <form method="POST" action="{{ route('groups.members.store', $group->id, false) }}" class="flex flex-col gap-3">
                @csrf
                <input type="hidden" name="dialog" value="add-member">
                <x-field type="select" label="Who" name="contact_id" required full :returned="old('dialog') === 'add-member'">
                    <option value="">Choose a person</option>
                    @foreach ($people as $person)
                        <option value="{{ $person->id }}" @selected(old('dialog') === 'add-member' && (string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-field>
                <x-field type="date" label="From" name="from" optional help="Today if blank" full :returned="old('dialog') === 'add-member'" />
                <x-form-actions>
                    <x-button size="sm">Add the member</x-button>
                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                </x-form-actions>
            </form>
        </x-dialog>
    </div>
@endif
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
                        <div class="flex flex-wrap items-center gap-2">
                        @if ($canManageRoles && ! $group->isCommittee())
                            {{-- Convenor is the one role of a focus group or team: given and ended here (#386). --}}
                            @forelse ($held->where('contact_id', $membership->contact_id) as $role)
                                @include('groups::partials.end-role', ['role' => $role, 'withdraw' => false])
                            @empty
                                @if ($membership->until_date === null)
                                    <x-dialog id="make-convenor-{{ $membership->id }}" title="Make {{ $membership->contact->name }} convenor of {{ $group->label() }}" trigger="Make convenor" button>
                                        <form method="POST" action="{{ route('groups.roles.store', $group->id, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="dialog" value="make-convenor-{{ $membership->id }}">
                                            <input type="hidden" name="contact_id" value="{{ $membership->contact_id }}">
                                            <input type="hidden" name="role" value="convenor">
                                            <x-field type="date" name="from" optional label="Convenor from" help="Today if blank" full :returned="old('dialog') === 'make-convenor-'.$membership->id" />
                                            {{-- A group has one convenor (#389): say whose role this ends. --}}
                                            @if ($convenors->whereNull('until_date')->isNotEmpty())
                                                <p class="text-sm">This ends {{ $convenors->whereNull('until_date')->map(fn ($role) => $role->contact->name.'’s')->join(', ', ' and ') }} role as convenor, the day before the new one starts. They stay a member.</p>
                                            @endif
                                            <x-form-actions>
                                                <x-button size="sm">Make convenor</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
                                @endif
                            @endforelse
                        @endif
                        @if ($membership->until_date === null)
                            @if ($canManageRoles || $held->where('contact_id', $membership->contact_id)->isEmpty())
                                <x-dialog id="end-membership-{{ $membership->id }}" title="End {{ $membership->contact->name }}'s membership" trigger="End membership" button>
                                    <form method="POST" action="{{ route('groups.members.end', $membership->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="dialog" value="end-membership-{{ $membership->id }}">
                                        <x-field type="date" name="until" optional label="Last day" help="Today if blank" full :returned="old('dialog') === 'end-membership-'.$membership->id" />
                                        <x-form-actions>
                                            <x-button size="sm">End membership</x-button>
                                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                        </x-form-actions>
                                    </form>
                                </x-dialog>
                            @else
                                <span class="text-muted">Has a role: an officer ends it first.</span>
                            @endif
                        @endif
                        {{-- Withdraw is always the last button (#385): the role's for a convenor, else the membership's. --}}
                        @if ($canManageRoles && ! $group->isCommittee())
                            @foreach ($held->where('contact_id', $membership->contact_id) as $role)
                                @include('groups::partials.withdraw', ['action' => route('groups.roles.withdraw', $role->id, false), 'what' => $role->contact->name.' as '.$role->role->label()])
                            @endforeach
                        @endif
                        @if ($held->where('contact_id', $membership->contact_id)->isEmpty())
                            @include('groups::partials.withdraw', ['action' => route('groups.memberships.withdraw', $membership->id, false), 'what' => 'the membership of '.$membership->contact->name])
                        @endif
                        </div>
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
