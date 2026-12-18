<x-bend-mail :name="$name" :why="'You get this email as a convenor of '.$group.' (or of the focus group it belongs to), or because you get these emails when a group has no convenor to ask.'">
{{ $person }} has asked to join {{ $group }}.

The request gives them no rights until it is accepted. Open the group's page to accept it, or to refuse it with a note.

<x-mail::button :url="$url">
Open the group
</x-mail::button>
</x-bend-mail>
