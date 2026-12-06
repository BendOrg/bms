{{-- Name and contact fields. $person is null on the Add form. --}}
<div class="flex flex-wrap gap-2">
    <x-input label="First name" name="first_name" required maxlength="100" :value="old('first_name', $person?->first_name)" />
    <x-input label="Last name" name="last_name" required maxlength="100" :value="old('last_name', $person?->last_name)" />
</div>
<div class="flex flex-wrap gap-2">
    <x-input label="Email" type="email" name="email" maxlength="255" :value="old('email', $person?->email)" />
    <x-input label="Phone" name="phone" maxlength="50" :value="old('phone', $person?->phone)" />
    <x-input label="Mobile" name="mobile" maxlength="50" :value="old('mobile', $person?->mobile)" />
</div>
<x-input label="Postal address" name="address" maxlength="500" full :value="old('address', $person?->address)" />
