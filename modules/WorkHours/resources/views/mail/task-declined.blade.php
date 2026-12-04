<x-mail::message>
Hello,

The task **{{ $taskName }}** ({{ $group }}, project {{ $project }}) was declined, with this note:

{{ $note }}

Hours recorded on it no longer count. They stay on your record with the note. If you think this is a mistake, talk to the group's convenors.

<x-mail::button :url="$url">
Open the task list
</x-mail::button>
</x-mail::message>
