@extends('layouts.app')
@section('title', 'Public holidays')
@section('content')
    <x-page-heading>Public holidays</x-page-heading>
    <p class="mb-6 text-sm text-bend-soft">Pay-by dates skip weekends and the holidays listed here. A wrong line is withdrawn with a reason, never edited. <a href="/settings" class="text-bend-teal underline">Policy settings</a></p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    @can('manage-holidays')
        <x-card tone="teal" class="mb-8"><form method="POST" action="/holidays" class="flex flex-wrap items-end gap-2 text-sm">
            @csrf
            <span class="w-full font-semibold text-bend-teal-dark">Add a holiday</span>
            <label class="block">Date
                <input type="date" name="holiday_date" required value="{{ old('holiday_date') }}" class="block rounded-lg border border-bend-line px-2 py-1">
            </label>
            <label class="block">Name
                <input name="name" required maxlength="80" value="{{ old('name') }}" class="block rounded-lg border border-bend-line px-2 py-1">
            </label>
            <label class="block grow">Note
                <input name="note" maxlength="160" value="{{ old('note') }}" class="block w-full rounded-lg border border-bend-line px-2 py-1">
            </label>
            <x-button>Add holiday</x-button>
            @if ($errors->any())
                <ul class="w-full list-disc pl-5 text-red-700">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
            @endif
        </form></x-card>
    @endcan

    @if ($lines->isEmpty())
        <p class="text-sm text-bend-soft">No holidays yet.</p>
    @else
        <x-table>
            <thead><tr><th>Date</th><th>Name</th><th>Note</th><th></th></tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr @class(['text-slate-400' => $line->withdrawn_at])>
                        <td>{{ $line->holiday_date->toDateString() }}</td>
                        <td class="@if ($line->withdrawn_at) line-through @endif">{{ $line->name }}</td>
                        <td>{{ $line->note }}</td>
                        <td>
                            @if ($line->withdrawn_at)
                                Withdrawn {{ $line->withdrawn_at->format('Y-m-d') }}: {{ $line->withdrawal_reason }}
                            @else
                                @can('manage-holidays')
                                    <form method="POST" action="/holidays/{{ $line->id }}/withdraw" class="flex gap-1">
                                        @csrf @method('PATCH')
                                        <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing this holiday" class="rounded-lg border border-bend-line px-2 py-1">
                                        <x-button variant="secondary" class="px-2 py-1">Withdraw</x-button>
                                    </form>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
