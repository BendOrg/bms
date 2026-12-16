<x-bend-mail :name="$name" why="You get this email because it is about your BMS log-in.">
One of your recovery codes was used to log in to the Bend Management System (BMS) on {{ $date }}, in place of a code from your two-step app. Each code works only once; you have {{ $left }} left. You can make a new set on My details.

If this was not you, someone knows your password and has one of your recovery codes. Tell a system admin straight away.
</x-bend-mail>
