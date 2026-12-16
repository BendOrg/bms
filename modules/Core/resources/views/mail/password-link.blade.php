<x-bend-mail :name="$name" why="You get this email because someone asked for a new password for this address on the BMS log-in page.">
Someone asked for a new password for this email. If it was you, use the button to choose a new password for the Bend Management System (BMS).

<x-mail::button :url="$url">
Choose a new password
</x-mail::button>

The link works once and for {{ $hours }} hours. If it stops working, ask for a new one with Forgot your password? on the log-in page. If you did not ask, you can ignore this mail.
</x-bend-mail>
