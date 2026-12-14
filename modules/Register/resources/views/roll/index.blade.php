@extends('layouts.app')
@section('title', 'NA Roll')
@section('content')
    <p class="text-sm text-bend-soft print:hidden"><a href="/register" class="text-bend-teal underline">Residents</a> › NA Roll</p>
    <x-page-heading>NA Roll</x-page-heading>
    <div class="mb-3 hidden print:block"><p class="text-sm">NA Roll, printed {{ $printedOn }}</p></div>

    <p class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
        <button type="button" data-print class="cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white">Print</button>
        <span class="text-sm text-bend-soft">Owners and tenants today, with the address for service of each.</span>
    </p>

    @forelse ($lots as $lot)
        <section class="mb-5 break-inside-avoid">
            <h2 class="text-lg font-semibold text-bend-teal-dark">Lot {{ $lot->lot_no }}</h2>
            <x-table>
                <thead><tr><th>Name</th><th>As</th><th>Since</th><th>Address for service</th><th>Email</th><th>Agent</th></tr></thead>
                <tbody>
                    @foreach ($owners[$lot->id] ?? [] as $owner)
                        <tr>
                            <td>{{ $owner->contact->name }}</td>
                            <td>Owner</td>
                            <td>{{ $owner->owned_from->format('j M Y') }}</td>
                            <td>@include('register::roll._address', ['contact' => $owner->contact, 'bendHome' => $bendHomes[$owner->contact_id] ?? null])</td>
                            <td>{{ $owner->contact->email }}</td>
                            <td>@if ($owner->agency){{ $owner->agency->name }}<br>@include('register::roll._address', ['contact' => $owner->agency, 'bendHome' => null])@endif</td>
                        </tr>
                    @endforeach
                    @foreach ($tenants[$lot->id] ?? [] as $stay)
                        <tr>
                            <td>{{ $stay->contact->name }}</td>
                            <td>Tenant</td>
                            <td>{{ $stay->moved_in->format('j M Y') }}</td>
                            <td>@include('register::roll._address', ['contact' => $stay->contact, 'bendHome' => $bendHomes[$stay->contact_id] ?? null])</td>
                            <td></td>
                            @php($agency = $stay->household->agentOn($today)?->agency)
                            <td>@if ($agency){{ $agency->name }}<br>@include('register::roll._address', ['contact' => $agency, 'bendHome' => null])@endif</td>
                        </tr>
                    @endforeach
                    @if (empty($owners[$lot->id]) && empty($tenants[$lot->id]))
                        <tr><td colspan="6" class="text-bend-soft">No owner or tenant on record.</td></tr>
                    @endif
                </tbody>
            </x-table>
        </section>
    @empty
        <p class="text-bend-soft">There are no lots yet.</p>
    @endforelse
@endsection
