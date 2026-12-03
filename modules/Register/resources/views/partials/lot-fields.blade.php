<div class="flex flex-wrap gap-2">
    <x-input label="Lot number" name="lot_no" required maxlength="20" :value="old('lot_no', $lot?->lot_no)" />
    <x-input label="House number" name="street_no" required maxlength="20" :value="old('street_no', $lot?->street_no)" />
    <x-input label="Unit entitlement" type="number" name="unit_entitlement" required step="0.01" min="0" :value="old('unit_entitlement', $lot?->unit_entitlement)" />
    <x-input label="Registered households" type="number" name="households_count" required min="0" max="20" :value="old('households_count', $lot?->households_count ?? 1)" />
</div>
<x-input label="Notes (optional)" type="textarea" name="notes" rows="2" maxlength="2000" full>{{ old('notes', $lot?->notes) }}</x-input>
