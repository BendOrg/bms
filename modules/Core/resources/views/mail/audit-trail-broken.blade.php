<x-bend-mail why="You get this email as an operations address for BMS (BMS_OPS_EMAIL).">
The nightly check of the whole audit trail on {{ $environment }} ({{ config('app.url') }}) found a problem at {{ $at }}:

@foreach ($lines as $line)
- {{ $line }}
@endforeach

The *Audit trail* page shows the same, and checks the whole chain each time it is opened until a check finds it intact. `docs/operations.md` ("When the audit chain check reports a break") says what to do. This mail comes every night until the problem is dealt with.
</x-bend-mail>
