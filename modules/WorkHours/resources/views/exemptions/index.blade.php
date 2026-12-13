@extends('layouts.app')
@section('title', 'Exemptions')
@section('content')
    <x-page-heading>Exemptions from work hours</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">A person is fully or partly exempt from work hours by a decision. The share is the part of their hours they do not owe: 1 is fully exempt, 0.5 is half. The exemption runs from the first day to the last day, both included. A wrong entry is withdrawn with a reason and entered again; it stays on the list, struck through.</p>

    @can('manage-exemptions')
        <x-card tone="leaf">
            <h2 class="mb-2 text-base font-semibold">Add an exemption</h2>
            <form method="POST" action="/work-hours/exemptions" class="flex flex-col gap-3">
                @csrf
                <div class="flex flex-wrap items-end gap-3">
                    <x-input type="select" name="contact_id" label="Person" required :error="$errors->first('contact_id')">
                        <option value="">Pick a person</option>
                        @foreach ($people as $person)
                            <option value="{{ $person->id }}" @selected((string) old('contact_id') === (string) $person->id)>{{ $person->name }}</option>
                        @endforeach
                    </x-input>
                    <x-input type="date" name="from" label="First exempt day" required :value="old('from')" :error="$errors->first('from')" />
                    <x-input type="date" name="to" label="Last exempt day (leave empty if open-ended)" :value="old('to')" :error="$errors->first('to')" />
                    <x-input type="number" name="share" label="Share (0.01 to 1)" required min="0.01" max="1" step="0.01" :value="old('share')" :error="$errors->first('share')" />
                </div>
                <div>
                    <x-input name="decision_ref" label="Decision" required maxlength="80" full wrapper="max-w-xl" :value="old('decision_ref')" :error="$errors->first('decision_ref')" />
                    <p class="mt-1 text-sm text-bend-soft">Write the decision only, for example 'CC 3 Mar 2027', or Child or Over 75 for an exemption by age. Never write any other reason, such as a health matter.</p>
                </div>
                <div><x-button>Add the exemption</x-button></div>
            </form>
        </x-card>
    @endcan

    <x-section-heading>Exemptions</x-section-heading>
    @if ($exemptions->isEmpty())
        <p class="text-sm text-bend-soft">No exemptions recorded.</p>
    @else
        <x-table>
            <thead>
                <tr><th>Person</th><th>From</th><th>Until (inclusive)</th><th>Share</th><th>Decision</th><th>Status</th></tr>
            </thead>
            <tbody>
                @foreach ($exemptions as $exemption)
                    @php $withdrawn = $exemption->withdrawn_at !== null; @endphp
                    <tr @class(['text-bend-soft' => $withdrawn])>
                        <td @class(['line-through' => $withdrawn])>{{ $exemption->contact->name }}</td>
                        <td @class(['whitespace-nowrap', 'line-through' => $withdrawn])>{{ $exemption->from_date->format('j M Y') }}</td>
                        <td @class(['whitespace-nowrap', 'line-through' => $withdrawn])>{{ $exemption->to_date?->format('j M Y') ?? 'Open-ended' }}</td>
                        <td @class(['tabular-nums', 'line-through' => $withdrawn])>{{ rtrim(rtrim(number_format($exemption->share, 2), '0'), '.') }}</td>
                        <td @class(['line-through' => $withdrawn])>{{ $exemption->decision_ref }}</td>
                        <td>
                            @if ($withdrawn)
                                <x-badge>Withdrawn</x-badge> {{ $exemption->withdrawal_reason }}
                            @elseif (Gate::allows('manage-exemptions'))
                                <form method="POST" action="/work-hours/exemptions/{{ $exemption->id }}/withdraw" class="flex gap-1">
                                    @csrf
                                    <x-input name="reason" required maxlength="255" placeholder="What was wrong with the entry (no personal reasons)" aria-label="What was wrong with this exemption entry (no personal reasons)" />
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
        @can('manage-exemptions')
            <p class="mt-2 text-sm text-bend-soft">When withdrawing, say what was wrong with the entry, never the reason for the exemption.</p>
        @endcan
    @endif
@endsection
