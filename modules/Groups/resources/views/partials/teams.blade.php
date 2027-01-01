{{-- The teams under $head, on the groups list and on the group's own page (#457). $counts is null for someone who may not
     see members, $join for someone who asks to join nothing. --}}
<x-table :label="'Teams of '.$head->name">
    <thead><tr><th>Team</th>@if ($counts !== null)<th>Members</th>@endif<th>Convenors and representatives</th>@if ($join !== null)<th>Join</th>@endif</tr></thead>
    <tbody>
        @foreach ($teams as $team)
            <tr>
                <td><a href="{{ route('groups.show', $team->id, false) }}">{{ $team->name }}</a></td>
                @if ($counts !== null)<td class="tabular-nums">{{ $counts[$team->id] ?? 0 }}</td>@endif
                <td>@include('groups::partials.holders', ['group' => $team])</td>
                @if ($join !== null)<td>@include('groups::partials.join', ['group' => $team])</td>@endif
            </tr>
        @endforeach
    </tbody>
</x-table>
