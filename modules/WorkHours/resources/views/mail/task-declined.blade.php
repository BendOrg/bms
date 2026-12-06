<x-mail::message>
Hello,

The task **{{ $taskName }}** ({{ $group }}, project {{ $project }}) was declined, with this note:

{{ $note }}

@if ($forName === null)
Hours recorded on it no longer count. They stay on your record with the note. If you think this is a mistake, talk to the group's convenors.

<x-mail::button :url="$url">
Open my hours
</x-mail::button>
@else
You get this because you look after {{ $forName }}. Hours recorded on it for {{ $forName }} no longer count. They stay on {{ $forName }}'s record with the note. If you think this is a mistake, talk to the group's convenors.

<x-mail::button :url="$url">
Open {{ $forName }}'s hours
</x-mail::button>
@endif
</x-mail::message>
