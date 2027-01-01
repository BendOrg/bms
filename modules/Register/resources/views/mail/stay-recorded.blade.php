<x-bend-mail :name="$name" :why="'You get this email because you own Lot '.$lotNo.'.'">
{{ $who }} has recorded a stay at Lot {{ $lotNo }}, as {{ $role }}, until about {{ $until }}.

If that is right, confirm it. If it is not, withdraw it. Both are on the lot's page.

<x-mail::button :url="$url">
Open the stay
</x-mail::button>
</x-bend-mail>
