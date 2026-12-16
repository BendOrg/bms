<div class="flex flex-wrap gap-2">
    <x-field label="Lot number" name="lot_no" required maxlength="20" :value="$lot?->lot_no" :error="null" />
    <x-field label="Unit entitlement" type="number" name="unit_entitlement" required step="0.01" min="0" :value="$lot?->unit_entitlement" :error="null" />
    <x-field label="Registered households" type="number" name="households_count" required min="0" max="20" :value="$lot?->households_count ?? 1" :error="null" />
</div>
<x-field label="Notes (optional)" type="textarea" name="notes" personal-note rows="2" maxlength="2000" full :error="null" :value="$lot?->notes"></x-field>
