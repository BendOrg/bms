@extends('layouts.app')
@section('title', 'Confirm your new log-in email')
@section('content')
    <x-page-heading>Confirm your new log-in email</x-page-heading>

    <x-card tone="teal">
        <div class="flex flex-col gap-4">
            @if ($newEmail === null)
                <p>This link does not work any more. It may be too old, a newer one may have been sent, or it was meant for someone else's log-in.</p>
                <p><x-button variant="secondary" size="sm" :href="route('core.me.email', [], false)">Ask for a new link</x-button></p>
            @else
                <p>From now on, log in with <strong>{{ $newEmail }}</strong>? Your old address gets a notice.</p>
                <form method="POST" action="{{ route('core.me.email.confirm', $token, false) }}">
                    @csrf
                    <x-button>Yes, use this email</x-button>
                </form>
                <p><x-button variant="secondary" size="sm" :href="$ownPage">Not now</x-button></p>
            @endif
        </div>
    </x-card>
@endsection
