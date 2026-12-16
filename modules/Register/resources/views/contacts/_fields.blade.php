{{-- A contact's details. $contact is null on the Add form. --}}
<x-field label="Organisation name (only for an organisation, such as a trust that owns a lot)" autocomplete="off" name="organisation_name" maxlength="120" full :value="$contact?->organisation_name" :error="null" />
<div class="flex flex-wrap gap-2">
    <x-field label="First name" autocomplete="off" name="first_name" :required="! $contact?->isOrganisation()" maxlength="100" :value="$contact?->first_name" :error="null" />
    <x-field label="Last name" autocomplete="off" name="last_name" :required="! $contact?->isOrganisation()" maxlength="100" :value="$contact?->last_name" :error="null" />
</div>
<p class="-mt-2 text-sm text-bend-soft">For an organisation, the names and email are the person we write to; an agency may have no such person.</p>
<div class="flex flex-wrap gap-2">
    <x-field label="Email" optional autocomplete="off" type="email" name="email" maxlength="255" :value="$contact?->email" :error="null" />
    <x-field label="Phone" optional autocomplete="off" name="phone" maxlength="50" :value="$contact?->phone" :error="null" />
    <x-field label="Mobile" optional autocomplete="off" name="mobile" maxlength="50" :value="$contact?->mobile" :error="null" />
</div>
<x-field label="Postal address" optional autocomplete="off" name="address" maxlength="500" full :value="$contact?->address" :error="null" />
<x-field label="Address for service (optional)" autocomplete="off" name="address_for_service" maxlength="500" full :value="$contact?->address_for_service" :error="null" />
<p class="text-sm text-bend-soft">Where Bend sends formal notices, if not the postal address.</p>
<x-field label="Notes for staff (optional)" type="textarea" name="notes" rows="2" maxlength="2000" full :error="null" :value="$contact?->notes"></x-field>
