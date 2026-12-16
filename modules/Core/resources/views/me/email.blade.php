@extends('layouts.app')
@section('title', 'Change your log-in email')
@section('content')
    <x-page-heading>Change your log-in email</x-page-heading>

    <x-card tone="teal">
        <div class="flex flex-col gap-4">
            <p>You log in with <strong>{{ $person->email }}</strong>. To change it, type the new address and, to show it is you, your current password{{ $twoStep ? ' and the code from your app' : '' }}.</p>
            <p class="text-sm text-bend-soft">We then mail a link to the new address. Your log-in moves there once you open that link while logged in, and the old address gets a notice. Until then you log in as before.</p>
            <form method="POST" action="{{ route('core.me.email.store', [], false) }}" class="flex flex-col gap-3">
                @csrf
                <x-field label="New email" type="email" name="email" required maxlength="255" autocomplete="email" full />
                <x-field label="Current password" type="password" name="current_password" required autocomplete="current-password" full />
                @if ($twoStep)
                    <x-field label="The 6-digit code from your app" name="current_code" required inputmode="numeric" autocomplete="one-time-code" maxlength="20" :old="false" />
                @endif
                <div><x-button>Send the link</x-button></div>
            </form>
            <p class="text-sm"><a href="{{ route('register.me', [], false) }}" class="text-bend-teal underline">Back to my details</a></p>
        </div>
    </x-card>
@endsection
