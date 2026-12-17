<x-bend-mail :name="$name" why="You get this email because it is now the log-in email of your BMS log-in.">
A system admin changed the log-in email of your Bend Management System (BMS) log-in to this address. From now on you log in with this email. Your password stays the same.

The reason they gave: {{ $reason }}

If you did not ask for this, contact a system admin.
</x-bend-mail>
