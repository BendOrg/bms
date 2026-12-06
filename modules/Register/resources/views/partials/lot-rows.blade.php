@forelse ($rows as $row)
    @php
        $lot = $row['lot'];
    @endphp
    <tr>
        <td><a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">{{ $lot->lot_no }}</a></td>
        <td>{{ $lot->street_no }}</td>
        <td class="tabular-nums">{{ $lot->unit_entitlement }}</td>
        <td class="tabular-nums">{{ $lot->households_count }}</td>
        <td>
            @forelse ($row['owners'] as $owner)
                @if ($owner->contact)
                    <a href="/register/people/{{ $owner->contact_id }}" class="text-bend-teal underline">{{ $owner->contact->name }}</a>
                @else
                    {{ $owner->organisation->name }}
                @endif
                {!! $loop->last ? '' : '<br>' !!}
            @empty
                <span class="text-bend-soft">no owner on record</span>
            @endforelse
        </td>
        <td>
            @forelse ($row['households'] as $entry)
                <div>
                    <b>{{ $entry['household']->label }}</b>
                    @forelse ($entry['residents'] as $occupancy)
                        <a href="/register/people/{{ $occupancy->contact_id }}" class="text-bend-teal underline">{{ $occupancy->contact->name }}</a>@if (in_array($occupancy->role, \Modules\Register\Models\Occupancy::TEMPORARY, true)) <x-badge kind="warn">{{ strtolower(\Modules\Register\Models\Occupancy::ROLES[$occupancy->role]) }}</x-badge>@endif{{ $loop->last ? '' : ',' }}
                    @empty
                        <x-badge kind="warn">empty</x-badge>
                    @endforelse
                </div>
            @empty
                <span class="text-bend-soft">no household</span>
            @endforelse
        </td>
        <td>
            @if ($row['households']->isEmpty())
                <x-badge>no household</x-badge>
            @elseif ($row['agreements_signed'] === $row['households']->count())
                <x-badge kind="signed">signed</x-badge>
            @else
                <x-badge kind="warn">no agreement{{ $row['households']->count() > 1 ? ' ('.$row['agreements_signed'].' of '.$row['households']->count().')' : '' }}</x-badge>
            @endif
        </td>
    </tr>
@empty
    <tr><td colspan="7" class="text-bend-soft">No lot matches.</td></tr>
@endforelse
