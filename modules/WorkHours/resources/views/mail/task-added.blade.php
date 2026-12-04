<x-mail::message>
Hello,

{{ $addedBy }} added a task to the {{ $group }} list, under the project {{ $project }}:

**{{ $taskName }}**

@if ($scope !== null)
Scope: {{ $scope }}
@endif

It is listed now and people can record hours on it. Please look at it on the task list: approve it, decline it with a note, or close it when the work is done.

<x-mail::button :url="$url">
Open the task list
</x-mail::button>

You get this email as a convenor of {{ $group }}, or as the secretary when the group has no other convenor.
</x-mail::message>
