@extends('layouts.app')
@section('title', 'Exemptions')
@section('content')
    <x-page-heading>Exemptions from work hours</x-page-heading>

    <x-help class="mb-4 max-w-3xl">A person is fully or partly exempt from work hours by a decision. The share is the part of their hours they do not owe: 1 is fully exempt, 0.5 is half. The exemption runs from the first day to the last day, both included. A wrong entry is withdrawn with a reason and entered again; it stays on the list, struck through.</x-help>

    @can('manage-exemptions')
        <x-card tone="leaf">
            <h2 class="mb-2 text-base font-semibold">Add an exemption</h2>
            <form method="POST" action="{{ route('wh.exemptions.store', [], false) }}" class="flex flex-col gap-3">
                @csrf
                <x-form-row>
                    <x-field type="select" name="contact_id" label="Person" required>
                        <option value="">Pick a person</option>
                        @foreach ($people as $person)
                            <option value="{{ $person->id }}" @selected((string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                        @endforeach
                    </x-field>
                    <x-field type="date" name="from" label="First exempt day" required />
                    <x-field type="date" name="to" label="Last exempt day (leave empty if open-ended)" />
                    <x-field type="number" name="share" label="Share (0.01 to 1)" required min="0.01" max="1" step="0.01" />
                </x-form-row>
                <div>
                    <x-field name="decision_ref" label="Decision" required maxlength="80" full wrapper="max-w-xl" />
                    <x-help class="mt-1">Write the decision only, for example 'CC 3 Mar 2027', or Child or Over 75 for an exemption by age. Never write any other reason, such as a health matter.</x-help>
                </div>
                <div><x-button>Add the exemption</x-button></div>
            </form>
        </x-card>
    @endcan

    <x-section-heading id="exemptions-heading">Exemptions</x-section-heading>
    @if ($exemptions->isEmpty())
        <x-empty>No exemptions recorded.</x-empty>
    @else
        <x-table labelledby="exemptions-heading">
            <thead>
                <tr><th>Person</th><th>From</th><th>Until (inclusive)</th><th>Share</th><th>Decision</th><th>Status</th></tr>
            </thead>
            <tbody>
                @foreach ($exemptions as $exemption)
                    @php $withdrawn = $exemption->withdrawn_at !== null; @endphp
                    <tr @class(['text-bend-soft' => $withdrawn])>
                        <td @class(['line-through' => $withdrawn])>{{ $exemption->contact->name }}</td>
                        <td @class(['whitespace-nowrap', 'line-through' => $withdrawn])>@date($exemption->from_date)</td>
                        <td @class(['whitespace-nowrap', 'line-through' => $withdrawn])>{{ \Modules\Core\Pages\Format::date($exemption->to_date) ?? 'Open-ended' }}</td>
                        <td @class(['tabular-nums', 'line-through' => $withdrawn])>@number($exemption->share)</td>
                        <td @class(['line-through' => $withdrawn])>{{ $exemption->decision_ref }}</td>
                        <td>
                            @if ($withdrawn)
                                <x-badge>Withdrawn</x-badge> {{ $exemption->withdrawal_reason }}
                            @elseif (Gate::allows('manage-exemptions'))
                                <form method="POST" action="{{ route('wh.exemptions.withdraw', $exemption->id, false) }}" class="flex items-end gap-1">
                                    @csrf
                                    {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                                    <x-field name="reason" personal-note required maxlength="255" label="What was wrong with the entry (no personal reasons)" :error="null" :old="false" />
                                    <x-button variant="secondary" size="sm">Withdraw</x-button>
                                </form>
                            @else
                                Current
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $exemptions->links() }}</div>
        @can('manage-exemptions')
            <x-help class="mt-2">When withdrawing, say what was wrong with the entry, never the reason for the exemption.</x-help>
        @endcan
    @endif
@endsection
