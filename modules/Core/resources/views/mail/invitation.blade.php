<x-mail::message>
Hello {{ $name }},

{{ $inviter }} has invited you to the Bend Management System (BMS). Use the button to choose your password.

<x-mail::button :url="$url">
Choose your password
</x-mail::button>

The link works once and for {{ $hours }} hours. If it stops working, ask a system admin for a new one.
</x-mail::message>
