<x-bend-mail :name="$name" why="You get this email because it was the log-in email of your BMS log-in until now.">
@if ($reason !== null)
Your BMS log-in email is now {{ $newEmail }}: the change a system admin asked for was confirmed at that address with your password. From now on you log in with that address.

The reason they gave: {{ $reason }}

If you did not do this, contact a system admin.
@else
Your BMS log-in email was changed to {{ $newEmail }}.

If this wasn't you, contact a system admin.
@endif
</x-bend-mail>
