<x-bend-mail :name="$name" why="You get this email because a system admin gave this address as the new log-in email for a BMS log-in.">
A system admin asked to change the log-in email of your Bend Management System (BMS) log-in to this address.

The reason they gave: {{ $reason }}

To agree, use the button and type your BMS password (and the code from your app, if you use two-step log-in). Until you do, you log in with your old email.

<x-mail::button :url="$url">
Confirm my new log-in email
</x-mail::button>

The link works once, for {{ $hours }} hours. If you did not ask for this, ignore this mail: nothing changes. You may also tell a system admin.
</x-bend-mail>
