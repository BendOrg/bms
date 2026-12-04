<x-mail::message>
Hello,

{{ $claimer }} claimed a job on the {{ $group }} job board:

**{{ $jobName }}**

@if ($hours !== null)
Finished on {{ $finished }}, {{ $hours }} hours{{ $estimate !== null ? ' (estimated '.$estimate.' hours)' : '' }}. The hours count already.
@endif

@if ($flagged)
**This claim is well over its estimate.** Please look at it closely.
@endif

Please check the job on the job board: mark it done, or say it is not finished yet with a note, which takes the hours back off and gives the job back.

<x-mail::button :url="$url">
Open the job board
</x-mail::button>

You get this email as a convenor of {{ $group }}, or as the secretary when the group has no other convenor.
</x-mail::message>
