{{-- One line of Record time (#466): the day, the hours and a note, with its own assignment behind a button. $n numbers
     the line, and $at is where its old input and errors are kept; the page's <template> has "__LINE__" there, which resources/ts/repeat.ts replaces for "Add more". --}}
<div role="group" aria-label="Line {{ $position }}" data-repeat-line="Line" class="min-w-0 rounded-lg border border-border bg-surface p-3">
    @if ($errors->has("{$at}.doubles"))
        <div role="alert" class="mb-2 text-sm text-danger">
            <p class="font-semibold">This line may already be recorded:</p>
            <ul class="ml-5 list-disc">@foreach ($errors->get("{$at}.doubles") as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            <p class="mt-1">{{ $errors->has("{$at}.hours") ? 'The day would have more hours than allowed, so change the hours, or withdraw a wrong line first.' : 'If it is not a double, tick "This is not a double" and record the hours again.' }}</p>
        </div>
    @endif
    <x-form-row>
        <x-field type="date" id="line-{{ $n }}-date" name="lines[{{ $n }}][work_date]" label="Date" required min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" :value="$day"
            hx-get="{{ route('wh.record.people', [], false) }}" hx-trigger="change" hx-target="#line-{{ $n }}-people" hx-swap="outerHTML" hx-include="#line-{{ $n }}-people select" />
        <x-field type="number" id="line-{{ $n }}-hours" name="lines[{{ $n }}][hours]" label="Hours" required min="0.01" max="{{ $maxHours }}" step="0.01" />
        <x-field id="line-{{ $n }}-note" name="lines[{{ $n }}][note]" label="Note (optional)" maxlength="255" aria-describedby="note-hint" wrapper="min-w-0 grow basis-full sm:basis-0" full />
        <x-button type="button" variant="outline" data-repeat-remove :hidden="$lineCount < 2">Remove</x-button>
    </x-form-row>
    @if ($errors->has("{$at}.doubles") && ! $errors->has("{$at}.hours"))
        <x-checkbox name="lines[{{ $n }}][not_a_double]" value="1" class="mt-2 text-sm font-semibold">This is not a double</x-checkbox>
    @endif
    {{-- Closed unless something in it was chosen or refused. --}}
    <details class="mt-2" data-repeat-keep @if ($chosenWorker !== '' || $chosen !== '' || filled(old("{$at}.count_in_period")) || $errors->hasAny(["{$at}.worker_contact_id", "{$at}.credit_contact_id", "{$at}.count_in_period"])) open @endif>
        <summary class="inline-flex cursor-pointer items-center rounded-lg border border-link px-2 py-1 text-xs text-link-hover select-none hover:bg-surface-muted pointer-coarse:min-h-11 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus">Change assignment</summary>
        <div class="mt-2 flex flex-col gap-3">
            @include('workhours::record._people')
            @if ($carryChoices !== [])
                <div>
                    <x-field type="select" id="line-{{ $n }}-period" name="lines[{{ $n }}][count_in_period]" label="Count these hours in" wrapper="min-w-0" class="min-w-0 max-w-full">
                        @foreach ($carryChoices as $choice)
                            @php($isThis = $choice->key() === $thisPeriod->key())
                            <option value="{{ $isThis ? '' : $choice->key() }}" @selected((string) old("{$at}.count_in_period") === ($isThis ? '' : $choice->key()))>
                                {{ $isThis ? 'The period the work was done in' : $choice->label() }}
                            </option>
                        @endforeach
                    </x-field>
                    <x-help class="mt-1 max-w-xl">Another period only moves where the hours count. The date stays as worked.</x-help>
                </div>
            @endif
        </div>
    </details>
</div>
