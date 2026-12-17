<x-bend-mail :name="$name" why="You get this email because it is the address you last used for your BMS log-in.">
On {{ $date }}, {{ $by }}, a system admin, gave your BMS log-in back at a new email, {{ $newEmail }}. From now on you log in with that address, not this one.

The reason they gave: {{ $reason }}

If you did not ask for this, tell another system admin straight away.
</x-bend-mail>
