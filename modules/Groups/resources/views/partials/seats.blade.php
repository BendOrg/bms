{{-- The Coordination Committee's three officer seats, in order; an empty seat says so (#368). --}}
@props(['seats', 'canManageRoles' => false])
<x-table class="mb-3" label="Officer seats">
    <thead><tr><th>Seat</th><th>Held by</th>@if ($canManageRoles)<th></th>@endif</tr></thead>
    <tbody>
        @foreach ($seats as $seat)
            @forelse ($seat['holders'] as $role)
                <tr>
                    <td>{{ $seat['label'] }}</td>
                    <td>{{ $role->contact->name }} <span class="text-muted">since {{ $role->from_date->format('j M Y') }}</span></td>
                    @if ($canManageRoles)<td>@include('groups::partials.end-role', ['role' => $role])</td>@endif
                </tr>
            @empty
                <tr>
                    <td>{{ $seat['label'] }}</td>
                    <td class="text-muted">Nobody holds this seat.</td>
                    @if ($canManageRoles)<td></td>@endif
                </tr>
            @endforelse
        @endforeach
    </tbody>
</x-table>
