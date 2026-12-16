<x-bend-mail :name="$name" why="You get this email because this address was given as the new log-in email for a BMS log-in.">
You asked to log in to the Bend Management System (BMS) with this email from now on. Use the button to confirm it. Until you do, you log in with your old email.

<x-mail::button :url="$url">
Confirm my new log-in email
</x-mail::button>

The link works for {{ $hours }} hours, while you are logged in to BMS. If you did not ask, you can ignore this mail: nothing changes.
</x-bend-mail>
