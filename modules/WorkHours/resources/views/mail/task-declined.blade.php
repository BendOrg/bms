<x-mail::message>
Hello,

The task **{{ $taskName }}** ({{ $group }}, project {{ $project }}) was declined, with this note:

{{ $note }}

@if ($own)
Your hours on it no longer count. They stay on your record with the note.

@endif
@if ($workedForNames !== '')
Hours you worked on it that counted for {{ $workedForNames }} no longer count. They stay on {{ $workedForNames }}'s {{ $workedForOne ? 'record' : 'records' }} with the note.

@endif
@if ($lookedAfterNames !== '')
You get this because you look after {{ $lookedAfterNames }}. Hours on it for {{ $lookedAfterNames }} no longer count. They stay on the record with the note.

@endif
If you think this is a mistake, talk to the group's convenors.

@if ($own)
<x-mail::button :url="$myUrl">
Open my hours
</x-mail::button>
@endif
@foreach ($hoursPages as $page)
<x-mail::button :url="$page['url']">
Open {{ $page['name'] }}'s hours
</x-mail::button>
@endforeach
</x-mail::message>
