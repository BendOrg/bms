@extends('layouts.app')
@section('title', 'Policy settings')
@section('content')
    <h2 class="mb-2 text-xl font-semibold">Policy settings</h2>
    <p class="mb-6 text-sm text-slate-600">Each rule is a dated line with the decision that set it. A change is a new line; a wrong line is withdrawn with a reason, never edited. Earlier periods keep the value in force at their start.</p>
    <p class="mb-6 text-sm"><a href="/holidays" class="underline">Public holidays</a></p>
    @if (session('status'))
        <p class="mb-4 rounded bg-green-50 px-3 py-2 text-sm text-green-800">{{ session('status') }}</p>
    @endif
    @forelse ($groups as $module => $entries)
        <section class="mb-10">
            <h3 class="mb-3 text-lg font-medium uppercase tracking-wide text-slate-500">{{ $module }}</h3>
            @foreach ($entries as $entry)
                @php($def = $entry['definition'])
                <div class="mb-4 rounded border border-slate-200 bg-white p-4" id="setting-{{ $def->key }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h4 class="font-medium">{{ $def->label }} <code class="text-xs text-slate-500">{{ $def->key }}</code></h4>
                        <span class="text-sm">In force today:
                            @if ($entry['now'] === null)<span class="text-amber-800">not set</span>
                            @elseif ($entry['now'] === '')<span class="text-slate-500">empty (no limit)</span>
                            @else<strong>{{ $entry['now'] }}</strong>@endif
                        </span>
                    </div>
                    @if ($def->help !== '')<p class="mt-1 text-sm text-slate-600">{{ $def->help }}</p>@endif

                    @if ($entry['lines']->isNotEmpty())
                        <table class="mt-3 w-full text-left text-sm">
                            <thead class="bg-slate-100"><tr><th class="px-2 py-1">From</th><th class="px-2 py-1">Value</th><th class="px-2 py-1">Decision</th><th class="px-2 py-1"></th></tr></thead>
                            <tbody>
                                @foreach ($entry['lines'] as $line)
                                    <tr class="border-t border-slate-200 align-top @if ($line->withdrawn_at) text-slate-400 @endif">
                                        <td class="px-2 py-1">{{ $line->effective_from->toDateString() }}</td>
                                        <td class="px-2 py-1 @if ($line->withdrawn_at) line-through @endif">{{ $line->value === '' ? '(empty)' : $line->value }}</td>
                                        <td class="px-2 py-1">{{ $line->decision_ref }}</td>
                                        <td class="px-2 py-1">
                                            @if ($line->withdrawn_at)
                                                Withdrawn {{ $line->withdrawn_at->format('Y-m-d') }}: {{ $line->withdrawal_reason }}
                                            @else
                                                @can('manage-settings')
                                                    <form method="POST" action="/settings/{{ $line->id }}/withdraw" class="flex gap-1">
                                                        @csrf @method('PATCH')
                                                        <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for withdrawing this line" class="rounded border border-slate-300 px-2 py-1">
                                                        <button type="submit" class="rounded border border-slate-300 px-2 py-1">Withdraw</button>
                                                    </form>
                                                @endcan
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="mt-3 text-sm text-slate-500">No lines yet.</p>
                    @endif

                    @can('manage-settings')
                        @include('core::settings.add', ['def' => $def])
                    @endcan
                </div>
            @endforeach
        </section>
    @empty
        <p class="text-sm text-slate-600">No module has defined any settings yet.</p>
    @endforelse
@endsection
