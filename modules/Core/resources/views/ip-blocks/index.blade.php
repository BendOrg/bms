@extends('layouts.app')
@section('title', 'Blocked addresses')
@section('content')
    <x-page-heading>Blocked addresses</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">An internet address is kept off the log-in page for {{ \Modules\Core\Security\SecurityConfig::int('ip_block_hours') }} hours after {{ \Modules\Core\Security\SecurityConfig::int('ip_block_failures') }} failed log-ins within {{ \Modules\Core\Security\SecurityConfig::int('ip_block_window_minutes') }} minutes, across any accounts. Lift a block when you know who it is, for example a household that mistyped its password.</p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <x-section-heading>Blocked now</x-section-heading>
    @if ($blocks->isEmpty())
        <p class="mb-6 text-sm text-bend-soft">No address is blocked.</p>
    @else
        <x-table class="mb-6">
            <thead><tr><th>Address</th><th>Blocked since</th><th>Until</th><th>Failed log-ins</th><th>Lift</th></tr></thead>
            <tbody>
                @foreach ($blocks as $block)
                    <tr>
                        <td class="font-mono">{{ $block->ip_address }}</td>
                        <td>{{ $block->created_at->timezone(config('app.timezone'))->format('j M Y, g:i a') }}</td>
                        <td>{{ $block->blocked_until->timezone(config('app.timezone'))->format('j M Y, g:i a') }}</td>
                        <td>{{ $block->failures }}</td>
                        <td>
                            <form method="POST" action="/ip-blocks/{{ $block->id }}/lift" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <x-input label="Reason" name="reason" :error="$errors->first('reason')" required />
                                <x-button size="sm" variant="secondary">Lift the block</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading>Ended in the last 30 days</x-section-heading>
    @if ($recent->isEmpty())
        <p class="text-sm text-bend-soft">None.</p>
    @else
        <x-table>
            <thead><tr><th>Address</th><th>Blocked since</th><th>Ended</th></tr></thead>
            <tbody>
                @foreach ($recent as $block)
                    <tr>
                        <td class="font-mono">{{ $block->ip_address }}</td>
                        <td>{{ $block->created_at->timezone(config('app.timezone'))->format('j M Y, g:i a') }}</td>
                        <td>
                            @if ($block->withdrawn_at)
                                Lifted {{ $block->withdrawn_at->timezone(config('app.timezone'))->format('j M Y, g:i a') }}: {{ $block->withdrawal_reason }}
                            @else
                                Ran out {{ $block->blocked_until->timezone(config('app.timezone'))->format('j M Y, g:i a') }}
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
