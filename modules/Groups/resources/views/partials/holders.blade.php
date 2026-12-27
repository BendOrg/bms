{{-- A group's convenors and representatives, as held today; a group with none but the committee is flagged. --}}
@forelse ($holders[$group->id] ?? [] as $role)
    {{ $role->contact->name }}@if ($role->represents_group_id !== null || $role->represents_contact_id !== null) <span class="text-muted">(represents {{ $role->representsGroup?->label() ?? $role->representsContact?->name }})</span>@endif{{ $loop->last ? '' : ',' }}
@empty
    @unless ($group->isCommittee())<x-badge kind="warn">no convenor</x-badge>@endunless
@endforelse
