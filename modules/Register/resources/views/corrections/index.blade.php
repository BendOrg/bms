@extends('layouts.app')
@section('title', 'Corrections to check')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Who lives where</a> › Corrections to check</p>
    <x-page-heading>Corrections to check</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <p class="mb-4 text-sm text-bend-soft">Changes neighbours asked for that they cannot make themselves, such as where they live. Make the change on the lot's page, then mark it done.</p>

    <x-section-heading tone="orange">To check ({{ $open->count() }})</x-section-heading>
    <x-table class="mb-6">
        <thead><tr><th>Who</th><th>Says now</th><th>Should be</th><th>Asked</th><th>Mark done</th></tr></thead>
        <tbody>
            @forelse ($open as $request)
                <tr>
                    <td><a href="/register/people/{{ $request->person_id }}" class="text-bend-teal underline">{{ $request->person->name() }}</a></td>
                    <td>{{ $request->current_value }}</td>
                    <td>{{ $request->requested_value }}</td>
                    <td>{{ $request->created_at->timezone('Australia/Sydney')->format('j M Y') }}</td>
                    <td>
                        <form method="POST" action="/register/corrections/{{ $request->id }}/done" class="flex flex-wrap items-center gap-2">
                            @csrf
                            @method('PATCH')
                            <input name="note" maxlength="1000" placeholder="Note (optional)" aria-label="Note (optional)" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                            <x-button size="sm">Done</x-button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-bend-soft">Nothing to check.</td></tr>
            @endforelse
        </tbody>
    </x-table>

    <x-section-heading tone="leaf">Done ({{ $done->count() }})</x-section-heading>
    <x-table>
        <thead><tr><th>Who</th><th>Says now</th><th>Should be</th><th>Done</th><th>Note</th></tr></thead>
        <tbody>
            @forelse ($done as $request)
                <tr>
                    <td><a href="/register/people/{{ $request->person_id }}" class="text-bend-teal underline">{{ $request->person->name() }}</a></td>
                    <td>{{ $request->current_value }}</td>
                    <td>{{ $request->requested_value }}</td>
                    <td>{{ $request->done_on->format('j M Y') }}@if ($request->done_by && isset($doers[$request->done_by])) by {{ $doers[$request->done_by]->name }}@endif</td>
                    <td>{{ $request->done_note }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-bend-soft">None yet.</td></tr>
            @endforelse
        </tbody>
    </x-table>
@endsection
