{{-- Every BMS mail is written inside this (#231): one greeting ("Hello Ann," or, without a name, "Hello,"),
     the body in the slot as Markdown, why the person gets the mail (`why`), and one sign-off.
     Keep the lines below unindented: the mail is Markdown, and indented lines would turn into code. --}}
@props(['name' => null, 'why' => null])
<x-mail::message>
Hello{{ $name !== null && $name !== '' ? ' '.$name : '' }},

{{ $slot }}

@if ($why !== null)
{{ $why }}

@endif
From the Bend Management System (BMS)
</x-mail::message>
