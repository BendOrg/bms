{{-- A contact's details. $contact is null on the Add form. --}}
<x-input label="Organisation name (only for an organisation, such as a trust that owns a lot)" name="organisation_name" maxlength="120" full :value="old('organisation_name', $contact?->organisation_name)" />
<div class="flex flex-wrap gap-2">
    <x-input label="First name" name="first_name" :required="! $contact?->isOrganisation()" maxlength="100" :value="old('first_name', $contact?->first_name)" />
    <x-input label="Last name" name="last_name" :required="! $contact?->isOrganisation()" maxlength="100" :value="old('last_name', $contact?->last_name)" />
</div>
<p class="-mt-2 text-sm text-bend-soft">For an organisation, the names and email are the person we write to; an agency may have no such person.</p>
<div class="flex flex-wrap gap-2">
    <x-input label="Email" type="email" name="email" maxlength="255" :value="old('email', $contact?->email)" />
    <x-input label="Phone" name="phone" maxlength="50" :value="old('phone', $contact?->phone)" />
    <x-input label="Mobile" name="mobile" maxlength="50" :value="old('mobile', $contact?->mobile)" />
</div>
<x-input label="Postal address" name="address" maxlength="500" full :value="old('address', $contact?->address)" />
<x-input label="Address for service (optional)" name="address_for_service" maxlength="500" full :value="old('address_for_service', $contact?->address_for_service)" />
<p class="text-sm text-bend-soft">Where Bend sends formal notices, if not the postal address.</p>
<x-input label="Notes for staff (optional)" :hint="false" type="textarea" name="notes" rows="2" maxlength="2000" full>{{ old('notes', $contact?->notes) }}</x-input>
