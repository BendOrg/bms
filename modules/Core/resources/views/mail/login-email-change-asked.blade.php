<x-bend-mail :name="$name" why="You get this email because it is the log-in email of your BMS log-in.">
A system admin asked to change your BMS log-in email to {{ $newEmail }}. We sent a link there. Nothing changes until it is opened within {{ $hours }} hours and your password is typed.

The reason they gave: {{ $reason }}

Until then you log in with this address as before. If you did not ask for this, contact a system admin.
</x-bend-mail>
