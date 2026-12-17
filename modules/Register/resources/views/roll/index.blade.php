@extends('layouts.app')
@section('title', 'NA Roll')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]" class="print:hidden">NA Roll</x-breadcrumb>
    <x-page-heading>NA Roll</x-page-heading>
    <x-print-header>Owners and tenants on the day printed, with the address for service of each.</x-print-header>

    <p class="mb-4 flex flex-wrap items-center gap-3 print:hidden">
        <x-print-button />
        <span class="text-sm text-bend-soft">Owners and tenants today, with the address for service of each.</span>
    </p>

    @forelse ($lots as $lot)
        <section class="mb-5 break-inside-avoid">
            <x-card-title id="lot-{{ $loop->index }}-heading">Lot {{ $lot->lot_no }}</x-card-title>
            <x-table labelledby="lot-{{ $loop->index }}-heading">
                <thead><tr><th>Name</th><th>As</th><th>Since</th><th>Address for service</th><th>Email</th><th>Agent</th></tr></thead>
                <tbody>
                    @foreach ($owners[$lot->id] ?? [] as $owner)
                        <tr>
                            <td>{{ $owner->contact->name }}</td>
                            <td>Owner</td>
                            <td>@date($owner->owned_from)</td>
                            <td>@include('register::roll._address', ['contact' => $owner->contact, 'bendHome' => $bendHomes[$owner->contact_id] ?? null])</td>
                            <td>{{ $owner->contact->email }}</td>
                            <td>@if ($owner->agency){{ $owner->agency->name }}<br>@include('register::roll._address', ['contact' => $owner->agency, 'bendHome' => null])@endif</td>
                        </tr>
                    @endforeach
                    @foreach ($tenants[$lot->id] ?? [] as $stay)
                        <tr>
                            <td>{{ $stay->contact->name }}</td>
                            <td>Tenant</td>
                            <td>@date($stay->moved_in)</td>
                            <td>@include('register::roll._address', ['contact' => $stay->contact, 'bendHome' => $bendHomes[$stay->contact_id] ?? null])</td>
                            <td></td>
                            @php($agency = $stay->household->agentOn($today)?->agency)
                            <td>@if ($agency){{ $agency->name }}<br>@include('register::roll._address', ['contact' => $agency, 'bendHome' => null])@endif</td>
                        </tr>
                    @endforeach
                    @if (empty($owners[$lot->id]) && empty($tenants[$lot->id]))
                        <x-empty colspan="6">No owner or tenant on record.</x-empty>
                    @endif
                </tbody>
            </x-table>
        </section>
    @empty
        <p class="text-bend-soft">There are no lots yet.</p>
    @endforelse
@endsection
