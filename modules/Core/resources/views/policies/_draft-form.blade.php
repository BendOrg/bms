{{-- A new draft. Values start as the version in force today, else the newest accepted one. $failed: this form came back with errors. --}}
@php
    $groups = [];
    foreach ($definitions as $definition) {
        $groups[$definition->module][] = $definition;
    }
    // Setting keys hold dots, so old('values.<key>') would read them as nesting; take the whole array instead.
    $typed = $failed ? (array) old('values', []) : [];
@endphp
<form method="POST" action="{{ route('core.policies.drafts.store', $policy->key, false) }}" enctype="multipart/form-data" @if ($failed) data-return-here @endif class="flex flex-col gap-4">
    @csrf
    <input type="hidden" name="form" value="draft">

    @if ($policy->kind === 'settings')
        @foreach ($groups as $module => $entries)
            <h3 class="text-sm font-semibold tracking-wide text-bend-teal-dark uppercase">{{ $modules[$module]->name ?? ucfirst($module) }}</h3>
            @foreach ($entries as $def)
                @php
                    $current = $typed[$def->key] ?? ($prefill[$def->key] ?? '');
                    $error = $failed ? $errors->first('values.'.$def->key) : null;
                @endphp
                <div class="max-w-xl" id="value-{{ $def->key }}">
                    <p class="text-sm font-semibold">{{ $def->label }} <code class="text-xs font-normal text-bend-soft">{{ $def->key }}</code></p>
                    @if ($def->help !== '')<p class="text-sm text-bend-soft">{{ $def->help }}</p>@endif
                    @if (in_array($def->kind, ['yesno', 'choice'], true))
                        <x-field :name="'values['.$def->key.']'" type="select" :aria-label="$def->label" :error="$error">
                            @foreach ($def->kind === 'yesno' ? ['yes', 'no'] : $def->choices as $choice)
                                <option value="{{ $choice }}" @selected((string) $current === (string) $choice)>{{ $choice }}</option>
                            @endforeach
                        </x-field>
                    @else
                        <x-field :name="'values['.$def->key.']'" maxlength="255" :aria-label="$def->label" :value="$current" :error="$error" :old="false" />
                    @endif
                </div>
            @endforeach
        @endforeach
    @endif

    <div class="grid max-w-xl gap-3 sm:grid-cols-2">
        <x-field name="adopted_on" type="date" label="Adopted on" required :value="$failed ? old('adopted_on') : ''" :error="$failed ? $errors->first('adopted_on') : null" :old="false" />
        <x-field name="in_effect_from" type="date" label="In effect from" :min="\Modules\Core\Policies\PolicyDrafts::mayStartInPast($policy) ? null : now()->toDateString()" required :value="$failed ? old('in_effect_from') : ''" :error="$failed ? $errors->first('in_effect_from') : null" :old="false" />
        <x-field name="adopted_by" label="Adopted by" required maxlength="120" placeholder="For example NA at the GM of 3 March 2027" :value="$failed ? old('adopted_by') : ''" :error="$failed ? $errors->first('adopted_by') : null" :old="false" />
        <x-field name="note" personal-note label="Decision" required maxlength="500" placeholder="For example CC 2026/12 item 4" :value="$failed ? old('note') : ''" :error="$failed ? $errors->first('note') : null" :old="false" />
    </div>
    <div class="max-w-xl">
        <x-field name="file" type="file" accept="application/pdf" :label="$policy->kind === 'document' ? 'The policy as a PDF (up to 20 MB)' : 'The policy as a PDF, if there is one (up to 20 MB)'" :required="$policy->kind === 'document'" :error="$failed ? $errors->first('file') : null" />
        <p class="mt-1 text-sm text-bend-soft">The file is chosen now and cannot be changed afterwards.</p>
    </div>
    @if ($failed && $errors->has('draft'))
        <p class="text-sm text-red-700">{{ $errors->first('draft') }}</p>
    @endif
    <div><x-button>Save draft</x-button></div>
</form>
