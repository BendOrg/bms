<?php

namespace Modules\Register\Signatures;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

/** Who owes a signature of a policy, and whether it is given. A signature counts for the version in force. */
class PolicySignatures
{
    public const ELECTRICITY_KEY = 'doc-electricity-agreement';

    /**
     * @return Collection<int, array{contact_id: int, household_id: ?int}>
     */
    public static function owed(Policy $policy, string $ymd): Collection
    {
        return match ($policy->signed_by) {
            'everyone' => self::everyone($ymd),
            'invoice_recipients' => self::invoiceRecipients(),
            default => collect(),
        };
    }

    public static function isSigned(Policy $policy, int $contactId, ?int $householdId, string $ymd): bool
    {
        return self::signature($policy, $contactId, $householdId, $ymd) !== null;
    }

    /** The not withdrawn signature, by this person for this household, of the version in force on the date. */
    public static function signature(Policy $policy, int $contactId, ?int $householdId, string $ymd): ?PolicySignature
    {
        $version = PolicyVersion::inForce($policy, $ymd);
        if ($version === null) {
            return null;
        }

        return PolicySignature::current()
            ->where('policy_version_id', $version->id)
            ->where('contact_id', $contactId)
            ->where(fn ($q) => $householdId === null ? $q->whereNull('household_id') : $q->where('household_id', $householdId))
            ->orderByDesc('signed_on')->orderByDesc('id')
            ->first();
    }

    /**
     * For each policy the household owes a signature of (its bill recipient signs): the version in force,
     * the signer, and the signature if given.
     *
     * @return list<array{policy: Policy, version: ?PolicyVersion, payer: ?Occupancy, signature: ?PolicySignature}>
     */
    public static function statusFor(Household $household, string $ymd): array
    {
        return self::statusForMany(collect([$household]), $ymd)[$household->id];
    }

    /**
     * statusFor() for many households at once, keyed by household id. The bill recipients, the policies,
     * the versions in force and the signatures are each read once for all of them, so the number of
     * queries does not grow with the households (#187).
     *
     * @param  Collection<int, Household>  $households
     * @return array<int, list<array{policy: Policy, version: ?PolicyVersion, payer: ?Occupancy, signature: ?PolicySignature}>>
     */
    public static function statusForMany(Collection $households, string $ymd): array
    {
        if ($households->isEmpty()) {
            return [];
        }
        $ids = $households->pluck('id')->all();

        // As Household::billRecipient(): the ticked resident living there now, the first if ever several.
        $payers = Occupancy::current()->whereIn('household_id', $ids)->whereNull('moved_out')
            ->where('receives_bills', true)->with('contact')->orderBy('id')->get()
            ->groupBy('household_id')->map(fn (Collection $rows) => $rows->first());

        $policies = Policy::query()->where('signed_by', 'invoice_recipients')->orderBy('title')->get();
        $versions = $policies->mapWithKeys(fn (Policy $policy) => [$policy->id => PolicyVersion::inForce($policy, $ymd)]);
        $versionIds = $versions->filter()->map(fn (PolicyVersion $version) => $version->id)->values()->all();

        $signatures = $versionIds === [] || $payers->isEmpty() ? collect() : PolicySignature::current()
            ->whereIn('policy_version_id', $versionIds)
            ->whereIn('household_id', $payers->keys()->all())
            ->orderByDesc('signed_on')->orderByDesc('id')
            ->get();

        $status = [];
        foreach ($households as $household) {
            $payer = $payers->get($household->id);
            $status[$household->id] = $policies->map(function (Policy $policy) use ($versions, $payer, $signatures, $household) {
                $version = $versions->get($policy->id);

                return [
                    'policy' => $policy,
                    'version' => $version,
                    'payer' => $payer,
                    'signature' => $payer === null || $version === null ? null : $signatures->first(
                        fn (PolicySignature $s) => (int) $s->policy_version_id === (int) $version->id
                            && (int) $s->contact_id === (int) $payer->contact_id
                            && (int) $s->household_id === (int) $household->id),
                ];
            })->all();
        }

        return $status;
    }

    /** The Electricity Agreement policy if it exists; reading never creates it. */
    public static function findElectricityAgreement(): ?Policy
    {
        return Policy::query()->where('key', self::ELECTRICITY_KEY)->first();
    }

    /**
     * The Electricity Agreement policy, created through the model (so audited) when missing. The move
     * of the old agreements and the seeder call this, as does anything that adds a version. It is created
     * on first need rather than by an empty migration, so a fresh database has an empty audit trail.
     */
    public static function electricityAgreement(): Policy
    {
        return self::findElectricityAgreement() ?? Policy::create([
            'key' => self::ELECTRICITY_KEY,
            'kind' => Policy::DOCUMENT,
            'title' => 'Electricity Agreement',
            'description' => 'The agreement the person who receives a household\'s bills signs for electricity.',
            'signed_by' => 'invoice_recipients',
            'module' => null,
        ]);
    }

    /** Version 1 of the Electricity Agreement, taken over from earlier records, with no file. */
    public static function firstElectricityVersion(string $ymd): PolicyVersion
    {
        $policy = self::electricityAgreement();

        return $policy->versions()->where('number', 1)->first() ?? self::takenOverVersion($policy, 1, $ymd, 'Version 1');
    }

    public static function takenOverVersion(Policy $policy, int $number, string $ymd, string $note): PolicyVersion
    {
        $version = new PolicyVersion;
        $version->policy_id = $policy->id;
        $version->number = $number;
        $version->status = PolicyVersion::ACCEPTED;
        $version->adopted_on = $ymd;
        $version->adopted_by = 'Taken over from the old agreements';
        $version->accepted_on = BendDate::now()->toDateString();
        $version->in_effect_from = $ymd;
        $version->note = mb_substr($note, 0, 500);
        $version->save();

        return $version;
    }

    /** @return Collection<int, array{contact_id: int, household_id: ?int}> */
    private static function everyone(string $ymd): Collection
    {
        $live = Contact::query()->whereNull('withdrawn_at')->select('id');
        $residents = Occupancy::current()->whereNull('moved_out')->whereIn('contact_id', $live)->pluck('contact_id');
        $carers = CarerLink::query()->inForce(CarbonImmutable::parse($ymd))->pluck('carer_contact_id');

        return $residents->merge($carers)->unique()->values()
            ->map(fn ($id) => ['contact_id' => (int) $id, 'household_id' => null]);
    }

    /** @return Collection<int, array{contact_id: int, household_id: ?int}> */
    private static function invoiceRecipients(): Collection
    {
        $households = Household::current()->select('id');

        return Occupancy::current()->whereNull('moved_out')->where('receives_bills', true)
            ->whereIn('household_id', $households)->orderBy('household_id')->get(['contact_id', 'household_id'])
            ->map(fn (Occupancy $o) => ['contact_id' => (int) $o->contact_id, 'household_id' => (int) $o->household_id])
            ->values();
    }
}
