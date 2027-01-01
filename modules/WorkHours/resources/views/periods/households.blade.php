@extends('layouts.app')
@section('title', 'Households '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Hours by household</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="households" /></div>
    </div>
    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Period overview</x-back-link>
        <x-print-button class="ml-auto" />
    </div>
    <x-help class="mb-4 max-w-3xl">Open a household to see its tasks, or a person to see their entries. Hours are listed under the household the person lived in on the day they worked. This page names people, so only a few may open it.</x-help>

    <x-table label="Hours by household">
        <thead>
            <tr><th>Lot</th><th>Household</th><th>People</th><th class="text-right">Tasks</th><th class="text-right">Hours</th></tr>
        </thead>
        <tbody>
            @foreach ([...$report->households, ...($report->elsewhere === null ? [] : [$report->elsewhere])] as $line)
                <tr class="break-inside-avoid">
                    <td class="whitespace-nowrap font-semibold">@if ($line->lotNo !== null) Lot {{ $line->lotNo }} @endif</td>
                    <td>
                        @if ($line->id === null)
                            {{ $line->label }}
                        @else
                            <a href="{{ route('wh.periods.household', [$period->key(), $line->id], false) }}">{{ $line->label }}</a>
                        @endif
                    </td>
                    <td>
                        @forelse ($line->people as $person)
                            <p><a href="{{ route('wh.periods.person', [$period->key(), $person->person->id], false) }}">{{ $person->name }}</a> <span class="text-muted tabular-nums">@hours($person->hours) h</span>@if ($person->listedUnder !== null)<span class="block text-xs text-muted">Hours are listed under {{ $person->listedUnder }}</span>@endif</p>
                        @empty
                            <span class="text-muted">Nobody</span>
                        @endforelse
                    </td>
                    <td class="text-right tabular-nums">{{ count($line->tasks) }}</td>
                    <td class="text-right font-semibold tabular-nums">@hours($line->hours)</td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
    <p class="mt-4 font-semibold">In all: @hours($report->total()) h</p>
@endsection
