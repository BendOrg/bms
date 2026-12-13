<x-mail::message>
Hello {{ $name }},

Use the button to choose a new password for the Bend Management System (BMS).

<x-mail::button :url="$url">
Choose a new password
</x-mail::button>

The link works once and for {{ $days }} days. If it stops working, ask a system admin for a new one.
</x-mail::message>
