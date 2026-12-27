{{-- Whose sheet: only people who lived at Bend or owned a lot there on some day its lines may carry, the dates open
     on the day it was handed in (#417). The "Handed in on" field reloads this through htmx. --}}
<div id="sheet-people" data-sheet-people>
    <x-field type="select" name="contact_id" label="Whose sheet" required full help="Only people who lived at Bend or owned a lot there while its dates were open." :returned="$returned">
        <option value="">Pick a person</option>
        @foreach ($people as $person)
            <option value="{{ $person->id }}" @selected($chosen === (string) $person->id)>{{ $person->name }}</option>
        @endforeach
    </x-field>
</div>
