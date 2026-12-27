{{-- Whom a line's hours count for: the same people Record time offers for the line's date (#417). The line's date
     field reloads this through htmx, keeping a choice while that person is still on the list. --}}
<div id="line-counts-for" data-line-counts-for class="min-w-0">
    <x-field type="select" name="credit_contact_id" label="These hours count for someone else" wrapper="min-w-0" class="min-w-0 max-w-full" :returned="$returned">
        <option value="">No, they count for {{ $sheet->contact?->name }}</option>
        @foreach ($countsFor as $other)
            @continue($other->id === $sheet->contact_id)
            <option value="{{ $other->id }}" @selected($chosen === (string) $other->id)>{{ $other->name }}</option>
        @endforeach
    </x-field>
</div>
