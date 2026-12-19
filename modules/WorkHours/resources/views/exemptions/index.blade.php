@extends('layouts.app')
@section('title', 'Exemptions')
@section('content')
    <x-page-heading>Exemptions from work hours</x-page-heading>

    <x-help class="mb-4 max-w-3xl">A person is fully or partly exempt from work hours by a decision. The share is the part of their hours they do not owe: 1 is fully exempt, 0.5 is half. The exemption runs from the first day to the last day, both included. A wrong entry is withdrawn with a reason and entered again; it stays on the list, struck through.</x-help>

    @can('manage-exemptions')
        <x-card tone="leaf">
            <x-heading size="base" colour="body" class="mb-2">Add an exemption</x-heading>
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
                    <tr @class(['text-muted' => $withdrawn])>
                        <x-struck :when="$withdrawn">{{ $exemption->contact->name }}</x-struck>
                        <x-struck :when="$withdrawn" class="whitespace-nowrap">@date($exemption->from_date)</x-struck>
                        <x-struck :when="$withdrawn" class="whitespace-nowrap">@date($exemption->to_date, 'Open-ended')</x-struck>
                        <x-struck :when="$withdrawn" class="tabular-nums">@number($exemption->share)</x-struck>
                        <x-struck :when="$withdrawn">{{ $exemption->decision_ref }}</x-struck>
                        <td>
                            @if ($withdrawn)
                                <x-badge>Withdrawn</x-badge> {{ $exemption->withdrawal_reason }}
                            @elsecan('manage-exemptions')
                                <x-dialog id="withdraw-exemption-{{ $exemption->id }}" title="Withdraw the exemption of {{ $exemption->contact->name }}" trigger="Withdraw" button>
                                    <form method="POST" action="{{ route('wh.exemptions.withdraw', $exemption->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="dialog" value="withdraw-exemption-{{ $exemption->id }}">
                                        <x-field name="reason" personal-note required maxlength="255" label="What was wrong with the entry (no personal reasons)" full :returned="old('dialog') === 'withdraw-exemption-'.$exemption->id" />
                                        <x-form-actions>
                                            <x-button size="sm">Withdraw</x-button>
                                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                        </x-form-actions>
                                    </form>
                                </x-dialog>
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
