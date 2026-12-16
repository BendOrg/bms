<?php

namespace Modules\Register\Occupancy;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;

/**
 * Agencies: organisation contacts that act as the agent of an owner or as the managing agent of a household.
 * The list offers every agency that is, or was, linked; a new one is added from the same form. Callers check
 * who may act; validation, the new contact and who may change an agency's details are here.
 */
class Agencies
{
    /** Why an owner may not change an agency's details, shown beside it and given with the refusal. */
    public const OTHER_LOTS = 'Other lots or owners use this agency. Ask whoever keeps the register to change its details.';

    /**
     * Organisation contacts linked as an agent by any unwithdrawn record, by name.
     *
     * @return Collection<int, Contact>
     */
    public function list(): Collection
    {
        return $this->listQuery()->orderBy('organisation_name')->orderBy('id')->get();
    }

    /** The listed agency with that id, or null when the id is not on the list. One query, not the whole list (#187). */
    public function listed(int|string $id): ?Contact
    {
        $id = trim((string) $id);
        if (! ctype_digit($id)) {
            return null;
        }

        return $this->listQuery()->whereKey((int) $id)->first();
    }

    /** @return Builder<Contact> */
    private function listQuery(): Builder
    {
        return Contact::offerable()
            ->whereNotNull('organisation_name')->where('organisation_name', '!=', '')
            ->where(fn ($q) => $q
                ->whereIn('id', HouseholdAgent::query()->whereNull('withdrawn_at')->whereNotNull('agent_contact_id')->select('agent_contact_id'))
                ->orWhereIn('id', LotOwner::query()->whereNull('withdrawn_at')->whereNotNull('agent_contact_id')->select('agent_contact_id')));
    }

    /**
     * Rules for the posted agency: "{$prefix}agency" is blank (none), a listed id, or "new" with the new agency's fields.
     *
     * @return array<string, mixed>
     */
    public function rules(string $prefix = ''): array
    {
        $field = "{$prefix}agency";
        $listed = null;
        $onList = function (string $attribute, mixed $value, Closure $fail) use (&$listed) {
            $value = trim((string) $value);
            if ($value === '' || $value === 'new') {
                return;
            }
            $listed ??= $this->list()->modelKeys();
            if (! ctype_digit($value) || ! in_array((int) $value, $listed, true)) {
                $fail('Choose an agency from the list.');
            }
        };

        $rules = [$field => ['nullable', 'string', $onList]];
        foreach ($this->fieldRules($prefix) as $key => $fieldRules) {
            $rules[$key] = ["exclude_unless:{$field},new", ...$fieldRules];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(string $prefix = ''): array
    {
        return [
            "{$prefix}agency_name.required" => "Give the agency's name.",
            "{$prefix}agency_service_address.required" => "Give the agency's service address.",
            "{$prefix}agency_email.email" => 'Give a valid email address.',
        ];
    }

    public const PERSON_EMAIL = "This email belongs to a person in BMS. Use the agency's own email.";

    /**
     * Rules for an agency's own six fields, as the edit form posts them. The email may not be a person's:
     * a tenant look-up by that email would then find two contacts and fail.
     *
     * @return array<string, list<mixed>>
     */
    public function fieldRules(string $prefix = ''): array
    {
        $notAPerson = function (string $attribute, mixed $value, Closure $fail) {
            $email = Str::lower(trim((string) $value));
            if ($email !== '' && Contact::query()->people()->where('email', $email)->exists()) {
                $fail(self::PERSON_EMAIL);
            }
        };

        return [
            "{$prefix}agency_name" => ['required', 'string', 'max:120'],
            "{$prefix}agency_first_name" => ['nullable', 'string', 'max:100'],
            "{$prefix}agency_last_name" => ['nullable', 'string', 'max:100'],
            "{$prefix}agency_service_address" => ['required', 'string', 'max:500'],
            "{$prefix}agency_phone" => ['nullable', 'string', 'max:50'],
            "{$prefix}agency_email" => ['nullable', 'email', 'max:255', $notAPerson],
        ];
    }

    /** Whether the validated data asks for a new agency. @param array<string, mixed> $data */
    public function isNew(array $data, string $prefix = ''): bool
    {
        return trim((string) ($data["{$prefix}agency"] ?? '')) === 'new';
    }

    /**
     * The agency the validated data names: null for none, the listed contact, or a new organisation contact
     * made from the fields. Call it inside the caller's transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function resolve(array $data, string $prefix = ''): ?Contact
    {
        $value = trim((string) ($data["{$prefix}agency"] ?? ''));
        if ($value === '') {
            return null;
        }
        if ($value !== 'new') {
            $listed = $this->listed($value);
            if ($listed === null) {
                throw ValidationException::withMessages(["{$prefix}agency" => 'Choose an agency from the list.']);
            }

            return $listed;
        }

        $agency = new Contact;
        $this->fill($agency, $data, $prefix);
        // An organisation contact never has a log-in.
        $agency->login = LoginKind::None;
        $agency->save();

        return $agency;
    }

    /** Saves the agency's six fields, validated with fieldRules(), through the instance. @param array<string, mixed> $data */
    public function update(Contact $agency, array $data): void
    {
        $this->fill($agency, $data);
        $agency->save();
    }

    /**
     * The links to the agency in force today or dated ahead: ownerships that have not ended, and household
     * records in force today on their household or applying from a later date. Withdrawn rows never count.
     *
     * @return array{owners: BaseCollection<int, LotOwner>, households: BaseCollection<int, HouseholdAgent>}
     */
    public function currentLinks(Contact $agency): array
    {
        $today = $this->today();

        $owners = LotOwner::current()->where('agent_contact_id', $agency->id)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))
            ->with(['lot', 'contact'])->orderBy('lot_id')->orderBy('id')->get();

        $households = HouseholdAgent::current()->where('agent_contact_id', $agency->id)
            ->with(['household.lot', 'household.agents'])->orderBy('applies_from')->orderBy('id')->get()
            ->filter(fn (HouseholdAgent $record) => $record->household->withdrawn_at === null
                && ($record->applies_from->toDateString() > $today || $record->household->agentOn($today)?->id === $record->id))
            ->values();

        return ['owners' => $owners->toBase(), 'households' => $households->toBase()];
    }

    /** Whether the agency has a current link (see currentLinks()) on the lot. */
    public function actsFor(Contact $agency, Lot $lot): bool
    {
        $links = $this->currentLinks($agency);

        return $links['owners']->contains(fn (LotOwner $o) => $o->lot_id === $lot->id)
            || $links['households']->contains(fn (HouseholdAgent $h) => $h->household->lot_id === $lot->id);
    }

    /**
     * An owner may change an agency's details only when every current link to it is theirs: an ownership
     * of their own (not a co-owner's), or a household on a lot they manage today. Never an organisation that
     * owns a lot, now or before: its details are its owner's, changed on its contact page (#184).
     */
    public function ownerMayEdit(Contact $agency, Contact $owner): bool
    {
        if (LotOwner::current()->where('contact_id', $agency->id)->exists()) {
            return false;
        }
        $links = $this->currentLinks($agency);
        if ($links['owners']->contains(fn (LotOwner $o) => (int) $o->contact_id !== (int) $owner->id)) {
            return false;
        }
        $lots = $links['owners']->map(fn (LotOwner $o) => $o->lot)
            ->merge($links['households']->map(fn (HouseholdAgent $h) => $h->household->lot));
        if ($lots->isEmpty()) {
            return false;
        }

        return $lots->unique('id')->every(fn ($lot) => $lot !== null && Gate::forUser($owner)->allows('manage-tenancies-on', $lot));
    }

    /** @param array<string, mixed> $data */
    private function fill(Contact $agency, array $data, string $prefix = ''): void
    {
        $agency->organisation_name = trim((string) $data["{$prefix}agency_name"]);
        $agency->first_name = $this->blankToNull($data["{$prefix}agency_first_name"] ?? null);
        $agency->last_name = $this->blankToNull($data["{$prefix}agency_last_name"] ?? null);
        $agency->address_for_service = $this->blankToNull($data["{$prefix}agency_service_address"] ?? null);
        $agency->phone = $this->blankToNull($data["{$prefix}agency_phone"] ?? null);
        $email = $this->blankToNull($data["{$prefix}agency_email"] ?? null);
        // Kept in lower case, as log-ins are.
        $agency->email = $email === null ? null : Str::lower($email);
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function today(): string
    {
        return BendDate::todayString();
    }
}
