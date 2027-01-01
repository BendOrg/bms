<x-bend-mail :name="$name" :why="'You get this email because you own Lot '.$lotNo.'.'">
The stay of {{ $who }} at Lot {{ $lotNo }}, as {{ $role }}, was expected to end on {{ $until }}. Nobody has told BMS that they have left.

- If they have left, press "Move out" and give the day.
- If they are staying longer, change the expected end. Until then BMS counts the stay as over.

<x-mail::button :url="$url">
Open the stay
</x-mail::button>
</x-bend-mail>
