@extends('layouts.app')
@section('title', 'Public holidays')
@section('content')
    <h2 class="mb-2 text-xl font-semibold">Public holidays</h2>
    <p class="mb-6 text-sm text-slate-600">Pay-by dates skip weekends and the holidays listed here. A wrong line is withdrawn with a reason, never edited. <a href="/settings" class="underline">Policy settings</a></p>
    @if (session('status'))
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>
    @endif

    @can('manage-holidays')
        <form method="POST" action="/holidays" class="mb-8 flex flex-wrap items-end gap-2 rounded border border-slate-200 bg-white p-4 text-sm">
            @csrf
            <span class="w-full font-medium">Add a holiday</span>
            <label class="block">Date
                <input type="date" name="holiday_date" required value="{{ old('holiday_date') }}" class="block rounded border border-slate-300 px-2 py-1">
            </label>
            <label class="block">Name
                <input name="name" required maxlength="80" value="{{ old('name') }}" class="block rounded border border-slate-300 px-2 py-1">
            </label>
            <label class="block grow">Note
                <input name="note" maxlength="160" value="{{ old('note') }}" class="block w-full rounded border border-slate-300 px-2 py-1">
            </label>
            <button type="submit" class="rounded bg-slate-900 px-3 py-1 font-medium text-white">Add holiday</button>
            @if ($errors->any())
                <ul class="w-full list-disc pl-5 text-red-700">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
            @endif
        </form>
    @endcan

    @if ($lines->isEmpty())
        <p class="text-sm text-slate-500">No holidays yet.</p>
    @else
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-100"><tr><th class="px-2 py-1">Date</th><th class="px-2 py-1">Name</th><th class="px-2 py-1">Note</th><th class="px-2 py-1"></th></tr></thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr class="border-t border-slate-200 align-top @if ($line->withdrawn_at) text-slate-400 @endif">
                        <td class="px-2 py-1">{{ $line->holiday_date->toDateString() }}</td>
                        <td class="px-2 py-1 @if ($line->withdrawn_at) line-through @endif">{{ $line->name }}</td>
                        <td class="px-2 py-1">{{ $line->note }}</td>
                        <td class="px-2 py-1">
                            @if ($line->withdrawn_at)
                                Withdrawn {{ $line->withdrawn_at->format('Y-m-d') }}: {{ $line->withdrawal_reason }}
                            @else
                                @can('manage-holidays')
                                    <form method="POST" action="/holidays/{{ $line->id }}/withdraw" class="flex gap-1">
                                        @csrf @method('PATCH')
                                        <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing this holiday" class="rounded border border-slate-300 px-2 py-1">
                                        <button type="submit" class="rounded border border-slate-300 px-2 py-1">Withdraw</button>
                                    </form>
                                @endcan
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
