@php($mine = old('setting_key') === $def->key)
<form method="POST" action="/settings" class="mt-3 flex flex-wrap items-end gap-2 border-t border-slate-200 pt-3 text-sm">
    @csrf
    <input type="hidden" name="setting_key" value="{{ $def->key }}">
    <span class="w-full font-medium">Add a line</span>
    <label class="block">Value
        @if ($def->kind === 'yesno')
            <select name="value" class="block rounded border border-slate-300 px-2 py-1">
                @foreach (['yes', 'no'] as $opt)<option value="{{ $opt }}" @selected($mine && old('value') === $opt)>{{ $opt }}</option>@endforeach
            </select>
        @elseif ($def->kind === 'choice')
            <select name="value" class="block rounded border border-slate-300 px-2 py-1">
                @foreach ($def->choices as $opt)<option value="{{ $opt }}" @selected($mine && old('value') === $opt)>{{ $opt }}</option>@endforeach
            </select>
        @else
            <input name="value" maxlength="255" value="{{ $mine ? old('value') : '' }}" @if ($def->kind === 'months') placeholder="1,7" @endif class="block rounded border border-slate-300 px-2 py-1">
        @endif
    </label>
    <label class="block">Starts on
        <input type="date" name="effective_from" required value="{{ $mine ? old('effective_from') : '' }}" class="block rounded border border-slate-300 px-2 py-1">
    </label>
    <label class="block grow">Decision it came from
        <input name="decision_ref" required maxlength="255" value="{{ $mine ? old('decision_ref') : '' }}" class="block w-full rounded border border-slate-300 px-2 py-1">
    </label>
    <button type="submit" class="rounded bg-slate-900 px-3 py-1 font-medium text-white">Add line</button>
    @if ($mine && $errors->any())
        <ul class="w-full list-disc pl-5 text-red-700">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif
</form>
