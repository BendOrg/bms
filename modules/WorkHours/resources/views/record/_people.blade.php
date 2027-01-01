{{-- Who did the work and whom it counts for on line $n: only people who lived at Bend or owned a lot there on the work
     date (#417). The line's date field reloads this through htmx, keeping a choice while that person is still on the list. --}}
<div id="line-{{ $n }}-people" data-people-for-date>
    @if (! $forOthers && $countsFor->isEmpty())
        <x-help>These hours count for you. They can count for someone you live with or care for, and nobody like that lived at Bend on this date.</x-help>
    @else
        <x-form-row>
            @if ($forOthers)
                <x-field type="select" id="line-{{ $n }}-worker" name="lines[{{ $n }}][worker_contact_id]" label="Who did the work" help="Only people who lived at Bend or owned a lot there on that date." wrapper="min-w-0" class="min-w-0 max-w-full">
                    <option value="">I did</option>
                    @foreach ($workers as $worker)
                        <option value="{{ $worker->id }}" @selected($chosenWorker === (string) $worker->id)>{{ $worker->name }}</option>
                    @endforeach
                </x-field>
            @endif
            @if ($countsFor->isNotEmpty())
                <x-field type="select" id="line-{{ $n }}-credit" name="lines[{{ $n }}][credit_contact_id]" label="These hours count for someone else" :help="$forOthers ? null : 'Only people who lived at Bend on that date.'" wrapper="min-w-0" class="min-w-0 max-w-full">
                    <option value="">No, they count for {{ $forOthers ? 'the person who did the work' : 'me' }}</option>
                    @foreach ($countsFor as $other)
                        <option value="{{ $other->id }}" @selected($chosen === (string) $other->id)>{{ $other->name }}</option>
                    @endforeach
                </x-field>
            @endif
        </x-form-row>
    @endif
</div>
