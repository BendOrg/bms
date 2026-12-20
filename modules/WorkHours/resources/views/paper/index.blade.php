@extends('layouts.app')
@section('title', 'Paper sheets')
@section('content')
    <x-page-heading>Paper sheets</x-page-heading>

    <x-help class="mb-4 max-w-3xl">For neighbours who do not use the web. Print a sheet for them, log it when it is handed in, enter its lines, then check that they add up to the total written on it. The lines can be dated as far back as was open on the day the sheet was handed in.</x-help>
    <p class="mb-4"><x-button variant="secondary" size="sm" :href="route('wh.paper.print', [], false)">Print a sheet</x-button></p>

    <x-section-heading id="sheets-heading">Sheets</x-section-heading>
    <div class="mb-3 flex flex-wrap gap-2">
        <x-dialog id="log-sheet" title="Log a handed-in sheet" trigger="Log a sheet" button>
            <form method="POST" action="{{ route('wh.paper.store', [], false) }}" enctype="multipart/form-data" class="flex flex-col gap-3">
                @csrf
                <input type="hidden" name="dialog" value="log-sheet">
                <x-field type="select" name="contact_id" label="Whose sheet" required full :returned="old('dialog') === 'log-sheet'">
                    <option value="">Pick a person</option>
                    @foreach ($people as $person)
                        <option value="{{ $person->id }}" @selected(old('dialog') === 'log-sheet' && (string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-field>
                <x-field type="date" name="received_date" label="Handed in on" required max="{{ $today->toDateString() }}" full :value="$today->toDateString()" :returned="old('dialog') === 'log-sheet'" />
                <x-field type="number" name="hours_on_sheet" label="Total hours written on it" required min="0" step="0.01" full :returned="old('dialog') === 'log-sheet'" />
                <x-field type="file" name="scan" label="Scan or photo (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" full :returned="old('dialog') === 'log-sheet'" />
                <x-form-actions>
                    <x-button size="sm">Log the sheet</x-button>
                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                </x-form-actions>
            </form>
        </x-dialog>
    </div>
    @if ($sheets->isEmpty())
        <x-empty>No sheets logged yet.</x-empty>
    @else
        <x-table labelledby="sheets-heading">
            <thead>
                <tr><th>Sheet</th><th>Whose</th><th>Handed in</th><th class="text-right">On the sheet</th><th class="text-right">Entered</th><th>Status</th></tr>
            </thead>
            <tbody>
                @foreach ($sheets as $sheet)
                    @php($struck = $sheet->withdrawn_at !== null)
                    <tr @class(['text-muted' => $struck])>
                        <x-struck :when="$struck" class="whitespace-nowrap"><a href="{{ route('wh.paper.show', $sheet->id, false) }}">{{ $sheet->ref }}</a></x-struck>
                        <x-struck :when="$struck">{{ $sheet->contact?->name }}</x-struck>
                        <x-struck :when="$struck" class="whitespace-nowrap">@date($sheet->received_date)</x-struck>
                        <x-struck :when="$struck" class="text-right tabular-nums">@hours((float) $sheet->hours_on_sheet)</x-struck>
                        <x-struck :when="$struck" class="text-right tabular-nums">@hours((float) $sheet->entered_hours)</x-struck>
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
