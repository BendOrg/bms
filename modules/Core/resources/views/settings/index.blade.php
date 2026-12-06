@extends('layouts.app')
@section('title', 'Policy settings')
@section('content')
    <x-page-heading>Policy settings</x-page-heading>
    <p class="mb-6 text-sm text-bend-soft">Each rule is a dated line with the decision that set it. A change is a new line; a wrong line is withdrawn with a reason, never edited. Earlier periods keep the value in force at their start.</p>
    <p class="mb-6 text-sm"><a href="/holidays" class="text-bend-teal underline">Public holidays</a></p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if (count($groups) > 1)
        <p class="mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>
    @endif
    @forelse ($groups as $module => $entries)
        @php
            $count = count($entries);
            $notSet = collect($entries)->where('now', null)->count();
            $hasError = $errors->any() && collect($entries)->contains(fn ($e) => $e['definition']->key === old('setting_key')
                || $e['lines']->contains('id', (int) old('withdraw_line')));
        @endphp
        <x-collapsible-section :tone="['orange', 'teal', 'amber', 'leaf'][$loop->index % 4]" :open="$hasError"
            :summary="$count.' '.Str::plural('setting', $count).($notSet > 0 ? ', '.$notSet.' not set' : '')">
            <x-slot:heading class="uppercase tracking-wide">{{ ['workhours' => 'Work hours'][$module] ?? $module }}</x-slot:heading>
            @foreach ($entries as $entry)
                @php($def = $entry['definition'])
                <x-card tone="teal" class="mb-4" id="setting-{{ $def->key }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h4 class="text-lg font-semibold text-bend-teal-dark">{{ $def->label }} <code class="text-xs font-normal text-bend-soft">{{ $def->key }}</code></h4>
                        <span class="text-sm">In force today:
                            @if ($entry['now'] === null)<x-badge kind="warn">not set</x-badge>
                            @elseif ($entry['now'] === '')<span class="text-bend-soft">empty (no limit)</span>
                            @else<strong>{{ $entry['now'] }}</strong>@endif
                        </span>
                    </div>
                    @if ($def->help !== '')<p class="mt-1 text-sm text-bend-soft">{{ $def->help }}</p>@endif

                    @if ($entry['lines']->isNotEmpty())
                        <x-table class="mt-3" quiet>
                            <thead><tr><th>From</th><th>Value</th><th>Decision</th><th></th></tr></thead>
                            <tbody>
                                {{-- Lines come newest first, so the last current line seen is the one that supersedes this one. A superseded line still holds for the dates before it. --}}
                                @php($newer = null)
                                @foreach ($entry['lines'] as $line)
                                    @php($supersededBy = $line->withdrawn_at ? null : $newer)
                                    <tr @class(['text-slate-400' => $line->withdrawn_at || $supersededBy])>
                                        <td>{{ $line->effective_from->toDateString() }}</td>
                                        <td @class(['line-through' => $line->withdrawn_at])>{{ $line->value === '' ? '(empty)' : $line->value }}</td>
                                        <td>{{ $line->decision_ref }}</td>
                                        <td>
                                            @if ($line->withdrawn_at)
                                                Withdrawn {{ $line->withdrawn_at->format('Y-m-d') }}: {{ $line->withdrawal_reason }}
                                            @elseif ($supersededBy)
                                                Superseded from {{ $supersededBy->effective_from->toDateString() }}
                                            @else
                                                @can('manage-settings')
                                                    @php($withdrawing = (int) old('withdraw_line') === $line->id)
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <x-button type="button" variant="secondary" size="sm" data-supersede="new-line-{{ $def->key }}"
                                                            data-value="{{ $line->value }}" data-from="{{ $line->effective_from->toDateString() }}">Supersede</x-button>
                                                        <x-button type="button" variant="secondary" size="sm" data-withdraw-open="withdraw-{{ $line->id }}" :hidden="$withdrawing">Withdraw</x-button>
                                                    </div>
                                                    {{-- Hidden until the Withdraw button opens it (resources/ts/setting-lines.ts); open again after a failed withdrawal. --}}
                                                    <form method="POST" action="/settings/{{ $line->id }}/withdraw" id="withdraw-{{ $line->id }}" @if (! $withdrawing) hidden @else data-return-here @endif
                                                        class="mt-2 flex flex-wrap items-center gap-1 print:hidden">
                                                        @csrf @method('PATCH')
                                                        <input type="hidden" name="withdraw_line" value="{{ $line->id }}">
                                                        <x-input name="reason" required maxlength="200" placeholder="Why is this line wrong?" aria-label="Reason for withdrawing this line" :value="$withdrawing ? old('reason') : ''" />
                                                        <x-button variant="danger" size="sm">Withdraw line</x-button>
                                                        <x-button type="button" variant="secondary" size="sm" data-withdraw-cancel>Cancel</x-button>
                                                        @if ($withdrawing && $errors->has('reason'))
                                                            <p class="w-full text-sm text-red-700">{{ $errors->first('reason') }}</p>
                                                        @endif
                                                    </form>
                                                @endcan
                                            @endif
                                        </td>
                                    </tr>
                                    @if (! $line->withdrawn_at)
                                        @php($newer = $line)
                                    @endif
                                @endforeach
                            </tbody>
                        </x-table>
                    @else
                        <p class="mt-3 text-sm text-bend-soft">No lines yet.</p>
                    @endif

                    @can('manage-settings')
                        @if ($entry['lines']->whereNull('withdrawn_at')->isEmpty())
                            <p class="mt-3 print:hidden">
                                <x-button type="button" variant="secondary" size="sm" data-supersede="new-line-{{ $def->key }}">
                                    {{ $entry['lines']->isEmpty() ? 'Add the first line' : 'Add a line' }}
                                </x-button>
                            </p>
                        @endif
                        @include('core::settings.add', ['def' => $def])
                    @endcan
                </x-card>
            @endforeach
        </x-collapsible-section>
    @empty
        <p class="text-sm text-bend-soft">No module has defined any settings yet.</p>
    @endforelse
@endsection
