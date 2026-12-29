<?php

namespace Modules\Register\Occupancy;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Security\SecurityConfig;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;

/**
 * The look-up policy of an owner's move-in (#189): whom an email names, whether an owner may move that
 * person in, and the daily limit on look-ups. An owner learns as little as possible about people already
 * in BMS, so every answer the owner may not have is the same no.
 */
class OwnerLookup
{
    private const DAY = 86400;

    public const TOO_MANY = 'Too many look-ups today. Try again tomorrow, or ask whoever keeps the register.';

    public function __construct(private readonly OwnerTenancies $owners) {}

    /**
     * Who the email belongs to: null for nobody, the person when exactly one current person has it, and
     * false when the answer must be no (several contacts, or one that is an organisation, withdrawn,
     * removed or waiting for removal). The owner is never told which.
     */
    public function findByEmail(string $email): Contact|false|null
    {
        $matches = Contact::query()->where('email', $email)->get();
        if ($matches->isEmpty()) {
            return null;
        }
        $person = $matches->first();
        if ($matches->count() > 1 || $person->isOrganisation() || $person->withdrawn_at !== null || $person->removed_at !== null
            || in_array($person->id, Contact::waitingRemovalIds(), true)) {
            return false;
        }

        return $person;
    }

    /**
     * Whether a known person may not be moved in by an owner: they live in another household as a home
     * (moving in would end it), already live in the chosen household, or own this lot today. With no
     * household chosen yet, a person anywhere in the lot's single household counts as already here.
     */
    public function refused(Contact $person, Lot $lot, ?Household $household): bool
    {
        if ($this->owners->ownershipOf($person, $lot) !== null) {
            return true;
        }
        $open = Occupancy::current()->where('contact_id', $person->id)->whereNull('moved_out')->get();

        return $open->contains(fn (Occupancy $o) => ! $o->isStay() || ($household !== null && $o->household_id === $household->id));
    }

    /**
     * Counts a look-up towards the owner's daily limit, refusals included. False, and nothing counted, once
     * the limit is reached: then nothing may be looked up.
     */
    public function count(Contact $owner): bool
    {
        $key = 'owner-lookup:'.$owner->id;
        if (RateLimiter::tooManyAttempts($key, SecurityConfig::intAt('register.owner_lookups_per_day'))) {
            return false;
        }
        RateLimiter::hit($key, self::DAY);

        return true;
    }

    /**
     * An agency's email an owner typed: refusing a person's email tells the owner that the person is in BMS, so
     * each one counts as a look-up, before it is checked (#440). None typed, or the one the agency has, asks nothing.
     */
    public function countAgencyEmail(Contact $owner, mixed $email, string $field = 'agency_email', ?string $has = null): void
    {
        $email = is_string($email) ? Str::lower(trim($email)) : '';
        if ($email === '' || $email === Str::lower((string) $has)) {
            return;
        }
        if (! $this->count($owner)) {
            throw ValidationException::withMessages([$field => self::TOO_MANY]);
        }
    }
}
