@extends('layouts.app')
@section('title', 'Paper sheets')
@section('content')
    <x-page-heading>Paper sheets</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash kind="error">{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">For neighbours who do not use the web. Print a sheet for them, log it when it is handed in, enter its lines, then check that they add up to the total written on it. The lines can be dated as far back as was open on the day the sheet was handed in.</p>
    <p class="mb-4 text-sm"><a href="/work-hours/paper/print">Print a sheet</a></p>

    <x-card tone="leaf">
        <h2 class="mb-2 text-base font-semibold">Log a handed-in sheet</h2>
        <form method="POST" action="/work-hours/paper" enctype="multipart/form-data" class="flex flex-col gap-3">
            @csrf
            <div class="flex flex-wrap items-end gap-3">
                <x-input type="select" name="contact_id" label="Whose sheet" required :error="$errors->first('contact_id')">
                    <option value="">Pick a person</option>
                    @foreach ($people as $person)
                        <option value="{{ $person->id }}" @selected((string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-input>
                <x-input type="date" name="received_date" label="Handed in on" required max="{{ $today->toDateString() }}" :value="old('received_date', $today->toDateString())" :error="$errors->first('received_date')" />
                <x-input type="number" name="hours_on_sheet" label="Total hours written on it" required min="0" step="0.01" :value="old('hours_on_sheet')" :error="$errors->first('hours_on_sheet')" />
                <x-input type="file" name="scan" label="Scan or photo (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" :error="$errors->first('scan')" />
            </div>
            <div><x-button>Log the sheet</x-button></div>
        </form>
    </x-card>

    <x-section-heading>Sheets</x-section-heading>
    @if ($sheets->isEmpty())
        <p class="text-sm text-bend-soft">No sheets logged yet.</p>
    @else
        <x-table>
            <thead>
                <tr><th>Sheet</th><th>Whose</th><th>Handed in</th><th class="text-right">On the sheet</th><th class="text-right">Entered</th><th>Status</th></tr>
            </thead>
            <tbody>
                @foreach ($sheets as $sheet)
                    @php($struck = $sheet->withdrawn_at !== null)
                    <tr @class(['text-bend-soft' => $struck])>
                        <td @class(['whitespace-nowrap', 'line-through' => $struck])><a href="/work-hours/paper/{{ $sheet->id }}">{{ $sheet->ref }}</a></td>
                        <td @class(['line-through' => $struck])>{{ $sheet->contact?->name }}</td>
                        <td @class(['whitespace-nowrap', 'line-through' => $struck])>{{ $sheet->received_date->format('j M Y') }}</td>
                        <td @class(['text-right tabular-nums', 'line-through' => $struck])>{{ \Modules\WorkHours\Entries\RecordEntry::number((float) $sheet->hours_on_sheet) }}</td>
                        <td @class(['text-right tabular-nums', 'line-through' => $struck])>{{ \Modules\WorkHours\Entries\RecordEntry::number((float) $sheet->entered_hours) }}</td>
                        <td>
                            @if ($struck)
                                <x-badge>Withdrawn</x-badge> {{ $sheet->withdrawal_reason }}
                            @elseif ($sheet->status === 'entered')
                                <x-badge kind="signed">Checked</x-badge>
                            @else
                                <x-badge kind="warn">To enter</x-badge>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $sheets->links() }}</div>
    @endif
@endsection
