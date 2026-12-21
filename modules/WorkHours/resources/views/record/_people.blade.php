{{-- Who did the work and whom it counts for: only people who lived at Bend or owned a lot there on the work date
     (#417). The date field reloads this through htmx, keeping a choice while that person is still on the list. --}}
<div id="people-for-date" data-people-for-date>
    <x-form-row>
        @if ($forOthers)
            <x-field type="select" name="worker_contact_id" label="Who did the work" help="Only people who lived at Bend or owned a lot there on that date." wrapper="min-w-0" class="min-w-0 max-w-full">
                <option value="">I did</option>
                @foreach ($workers as $worker)
                    <option value="{{ $worker->id }}" @selected($chosenWorker === (string) $worker->id)>{{ $worker->name }}</option>
                @endforeach
            </x-field>
        @endif
        @if ($countsFor->isNotEmpty())
            <x-field type="select" name="credit_contact_id" label="These hours count for someone else" :help="$forOthers ? null : 'Only people who lived at Bend on that date.'" wrapper="min-w-0" class="min-w-0 max-w-full">
                <option value="">No, they count for {{ $forOthers ? 'the person who did the work' : 'me' }}</option>
                @foreach ($countsFor as $other)
                    <option value="{{ $other->id }}" @selected($chosen === (string) $other->id)>{{ $other->name }}</option>
                @endforeach
            </x-field>
        @endif
    </x-form-row>
</div>
