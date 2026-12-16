<x-bend-mail :name="$name" why="You get this email because this address was entered for you in BMS.">
{{ $inviter }} has invited you to the Bend Management System (BMS). To choose your password, open the log-in page, choose Forgot your password? and enter this email address. We will send you a link.

<x-mail::button :url="$loginUrl">
Open the log-in page
</x-mail::button>
</x-bend-mail>
