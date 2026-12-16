<x-bend-mail :name="$name" :why="'You get this email as a convenor of '.$group.', or because you get these emails when a group has no other convenor.'">
@if ($board)
{{ $addedBy }} posted a job on the job board for {{ $group }}, under the project {{ $project }}:
@else
{{ $addedBy }} added a task to the {{ $group }} list, under the project {{ $project }}:
@endif

**{{ $taskName }}**

@if ($scope !== null)
Scope: {{ $scope }}
@endif

@if ($board)
It is on the job board now and a neighbour can take it. When it is claimed you get another email, and you check it then: done, or not finished yet.

<x-mail::button :url="$url">
Open the job board
</x-mail::button>
@else
It is listed now and people can record hours on it. Please look at it on the task list: approve it, decline it with a note, or close it when the work is done.

<x-mail::button :url="$url">
Open the task list
</x-mail::button>
@endif
</x-bend-mail>
