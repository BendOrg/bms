<x-bend-mail :name="$name">
{{ $askedBy }} has a question about {{ $whose }}:

**{{ $line }}**

{{ $asked }}

On My hours you can say that it is right, correct it, or withdraw it. The hours count as recorded until then, and stay that way if you do nothing.

<x-mail::button :url="$url">
Answer on My hours
</x-mail::button>
</x-bend-mail>
