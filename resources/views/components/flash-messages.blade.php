{{-- The messages a page shows after a redirect (#217): the session's status, its warning, and the
     form errors (one, or a list of them). `inline` leaves the errors to the page, which shows them beside the fields;
     `except` names error keys the page shows itself. --}}
@props(['inline' => false, 'except' => []])
@php
    $bag = session('errors')?->getBag('default');
    $messages = ! $inline && $bag !== null
        ? collect($bag->getMessages())->except((array) $except)->flatten()->values()
        : collect();
@endphp
@if (session('status'))
    <x-flash>{{ session('status') }}</x-flash>
@endif
@if (session('warning'))
    <x-flash warn>{{ session('warning') }}</x-flash>
@endif
@if ($messages->count() === 1)
    <x-flash kind="error">{{ $messages->first() }}</x-flash>
@elseif ($messages->isNotEmpty())
    <x-flash kind="error">
        <ul class="list-disc pl-5">@foreach ($messages as $message)<li>{{ $message }}</li>@endforeach</ul>
    </x-flash>
@endif
