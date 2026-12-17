@extends('layouts.app')
@section('title', 'Blocked addresses')
@section('content')
    <x-page-heading>Blocked addresses</x-page-heading>
    <x-help class="mb-4">An internet address is kept off the log-in page for {{ \Modules\Core\Security\SecurityConfig::int('ip_block_hours') }} hours after {{ \Modules\Core\Security\SecurityConfig::int('ip_block_failures') }} failed log-ins within {{ \Modules\Core\Security\SecurityConfig::int('ip_block_window_minutes') }} minutes, across any accounts. Lift a block when you know who it is, for example a household that mistyped its password.</x-help>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <x-section-heading id="blocked-heading">Blocked now</x-section-heading>
    @if ($blocks->isEmpty())
        <x-empty class="mb-6">No address is blocked.</x-empty>
    @else
        <x-table class="mb-6" labelledby="blocked-heading">
            <thead><tr><th>Address</th><th>Blocked since</th><th>Until</th><th>Failed log-ins</th><th>Lift</th></tr></thead>
            <tbody>
                @foreach ($blocks as $block)
                    <tr>
                        <td class="font-mono">{{ $block->ip_address }}</td>
                        <td>@datetime($block->created_at)</td>
                        <td>@datetime($block->blocked_until)</td>
                        <td>{{ $block->failures }}</td>
                        <td>
                            <form method="POST" action="{{ route('core.ip-blocks.lift', $block->id, false) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <x-field label="Reason" name="reason" personal-note required :old="false" />
                                <x-button size="sm" variant="secondary">Lift the block</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading id="ended-heading">Ended in the last 30 days</x-section-heading>
    @if ($recent->isEmpty())
        <x-empty>None.</x-empty>
    @else
        <x-table labelledby="ended-heading">
            <thead><tr><th>Address</th><th>Blocked since</th><th>Ended</th></tr></thead>
            <tbody>
                @foreach ($recent as $block)
                    <tr>
                        <td class="font-mono">{{ $block->ip_address }}</td>
                        <td>@datetime($block->created_at)</td>
                        <td>
                            @if ($block->withdrawn_at)
                                Lifted @datetime($block->withdrawn_at): {{ $block->withdrawal_reason }}
                            @else
                                Ran out @datetime($block->blocked_until)
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
