@php($mine = old('setting_key') === $def->key)
{{-- Hidden until a Supersede or "Add the first line" button opens it (resources/ts/setting-lines.ts). It comes back open after a failed save. --}}
<form method="POST" action="/settings" id="new-line-{{ $def->key }}" @if (! $mine) hidden @endif @if ($mine && $errors->any()) data-return-here @endif data-new-line
    class="mt-3 flex flex-wrap items-end gap-2 border-t border-bend-line pt-3 text-sm print:hidden">
    @csrf
    <input type="hidden" name="setting_key" value="{{ $def->key }}">
    <span class="w-full font-semibold text-bend-teal-dark" data-new-line-title>New line</span>
        @if ($def->kind === 'yesno')
            <x-input label="Value" type="select" name="value">
                @foreach (['yes', 'no'] as $opt)<option value="{{ $opt }}" @selected($mine && old('value') === $opt)>{{ $opt }}</option>@endforeach
            </x-input>
        @elseif ($def->kind === 'choice')
            <x-input label="Value" type="select" name="value">
                @foreach ($def->choices as $opt)<option value="{{ $opt }}" @selected($mine && old('value') === $opt)>{{ $opt }}</option>@endforeach
            </x-input>
        @else
            <x-input label="Value" name="value" maxlength="255" :value="$mine ? old('value') : ''" :placeholder="$def->kind === 'months' ? '1,7' : null" />
        @endif
    <x-input label="Starts on" type="date" name="effective_from" required :value="$mine ? old('effective_from') : ''" />
    <x-input label="Decision it came from" name="decision_ref" required maxlength="255" :value="$mine ? old('decision_ref') : ''" full wrapper="grow" />
    <div class="flex gap-2">
        <x-button>Add line</x-button>
        <x-button type="button" variant="secondary" data-new-line-cancel>Cancel</x-button>
    </div>
    @if ($mine && $errors->any())
        <ul class="w-full list-disc pl-5 text-red-700">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
</form>
