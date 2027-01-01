{{-- Who did the work and whom it counts for on line $n: only people who lived at Bend or owned a lot there on the work
     date (#417). The line's date field reloads this through htmx, keeping a choice while that person is still on the list. --}}
<div id="line-{{ $n }}-people" data-people-for-date>
    <x-form-row>
        @if ($forOthers)
            <x-field type="select" id="line-{{ $n }}-worker" name="lines[{{ $n }}][worker_contact_id]" label="Who did the work" wrapper="min-w-0" class="min-w-0 max-w-full">
                <option value="">I did</option>
                @foreach ($workers as $worker)
                    <option value="{{ $worker->id }}" @selected($chosenWorker === (string) $worker->id)>{{ $worker->name }}</option>
                @endforeach
            </x-field>
        @endif
        <x-field type="select" id="line-{{ $n }}-credit" name="lines[{{ $n }}][credit_contact_id]" label="Who do these hours count for?" wrapper="min-w-0" class="min-w-0 max-w-full">
            <option value="">{{ $forOthers ? 'The person who did the work' : 'Me' }}</option>
            @foreach ($countsFor as $other)
                @continue(! $forOthers && $other->is($me))
                <option value="{{ $other->id }}" @selected($chosen === (string) $other->id)>{{ $other->name }}</option>
            @endforeach
        </x-field>
    </x-form-row>
    <x-help class="mt-1">{{ $forOthers ? 'The lists show' : 'You can give these hours to someone else: they then count for that person, not for you. The list shows' }} everyone who lived at Bend or owned a lot there on that date.</x-help>
</div>
