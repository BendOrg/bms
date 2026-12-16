@extends('layouts.app')
@section('title', 'Your recovery codes')
@section('content')
    <x-page-heading>Your recovery codes</x-page-heading>
    <x-print-header>Two-step log-in recovery codes for {{ auth()->user()->name }}. Each works once.</x-print-header>

    <x-card tone="amber">
        <div class="flex flex-col gap-4">
            <p>Save these codes somewhere safe. Each works once if you lose your phone. This is the only time they are shown.</p>
            <ul class="grid w-fit grid-cols-2 gap-x-8 gap-y-1 font-mono text-lg">
                @foreach ($codes as $code)
                    <li>{{ $code }}</li>
                @endforeach
            </ul>
            <div><x-print-button>Print these codes</x-print-button></div>
            <form method="GET" action="{{ route('register.me', [], false) }}" class="flex flex-wrap items-center gap-3">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" required> I have saved these codes</label>
                <x-button>Done</x-button>
            </form>
        </div>
    </x-card>
@endsection
