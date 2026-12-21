{{-- Whom the hours may count for: people who lived at Bend or owned a lot there on the work date (#417). The date field reloads this
     through htmx, keeping the choice when that person is still on the list. --}}
<div id="counts-for" data-counts-for class="min-w-0">
    @if ($countsFor->isNotEmpty())
        <x-field type="select" name="credit_contact_id" label="These hours count for someone else" help="Only people who lived at Bend or owned a lot there on that date." wrapper="min-w-0" class="min-w-0 max-w-full">
            <option value="">No, they count for {{ $forOthers ? 'the person who did the work' : 'me' }}</option>
            @foreach ($countsFor as $other)
                <option value="{{ $other->id }}" @selected($chosen === (string) $other->id)>{{ $other->name }}</option>
            @endforeach
        </x-field>
    @endif
</div>
