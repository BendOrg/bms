<?php

namespace Modules\Register\Api;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Modules\Core\Settings\PolicySettings;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnStays;

/**
 * What other modules read from the register: lots, households, who lived where and who owned what between
 * two dates. They use this, never Register's models, so the register's rules (withdrawn rows left out, an
 * end date being the first day no longer there, which roles are stays) are stated here once.
 *
 * Dates are taken as calendar days (their toDateString()); both ends of a range count. The records give
 * the first and the last day.
 */
class RegisterReader
{
    /** The roles someone lives in a household as: key => name for people. */
    public const ROLES = Occupancy::ROLES;

    /** The policy in force, for what a declared stay counts for (housemateIds, #180). */
    public function __construct(private readonly PolicySettings $settings) {}

    /** @return list<LotRecord> the current lots, in natural lot-number order */
    public function lots(): array
    {
        return Lot::current()->get()
            ->sort(fn (Lot $a, Lot $b): int => strnatcmp($a->lot_no, $b->lot_no) ?: $a->id <=> $b->id)
            ->map(fn (Lot $lot) => self::lotOf($lot))
            ->values()->all();
    }

    /**
     * @param  list<int>  $lotIds
     * @return array<int, HouseholdRecord> the current households on those lots, by id
     */
    public function households(array $lotIds): array
    {
        return Household::current()->whereIn('lot_id', $lotIds)->get()
            ->mapWithKeys(fn (Household $h) => [$h->id => self::householdOf($h)])
            ->all();
    }

    /**
     * The labels of the households, withdrawn ones too (a record may still point at one).
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function householdLabels(array $ids): array
    {
        return $ids === [] ? [] : Household::query()->whereIn('id', $ids)->pluck('label', 'id')->map(fn ($label) => (string) $label)->all();
    }

    /**
     * Stays and homes that ran on some day from $from to $to, by person, first day and id.
     *
     * @param  list<int>|null  $householdIds  only in these households
     * @return list<StayRecord>
     */
    public function staysBetween(CarbonInterface $from, CarbonInterface $to, ?array $householdIds = null, ?int $contactId = null): array
    {
        return Occupancy::current()
            ->livingBetween($from->toDateString(), $to->toDateString())
            ->when($householdIds !== null, fn ($q) => $q->whereIn('household_id', $householdIds))
            ->when($contactId !== null, fn ($q) => $q->where('contact_id', $contactId))
            ->orderBy('contact_id')->orderBy('moved_in')->orderBy('id')
            ->get()->map(self::stayOf(...))->all();
    }

    /**
     * The person's homes (not stays, as Occupancy::isStay() decides) that ran on some day from $from to $to.
     *
     * @return list<StayRecord>
     */
    public function homesBetween(int $contactId, CarbonInterface $from, CarbonInterface $to): array
    {
        return Occupancy::current()->homes()->where('contact_id', $contactId)
            ->livingBetween($from->toDateString(), $to->toDateString())
            ->orderBy('moved_in')->orderBy('id')
            ->get()->map(self::stayOf(...))->all();
    }

    /**
     * Ownerships that ran on some day from $from to $to, by lot, first day and id.
     *
     * @param  list<int>|null  $lotIds  only of these lots
     * @return list<OwnershipRecord>
     */
    public function ownershipsBetween(CarbonInterface $from, CarbonInterface $to, ?array $lotIds = null, ?int $contactId = null): array
    {
        return LotOwner::current()
            ->owningBetween($from->toDateString(), $to->toDateString())
            ->when($lotIds !== null, fn ($q) => $q->whereIn('lot_id', $lotIds))
            ->when($contactId !== null, fn ($q) => $q->where('contact_id', $contactId))
            ->orderBy('lot_id')->orderBy('owned_from')->orderBy('id')
            ->get()->map(self::ownershipOf(...))->all();
    }

    /** One ownership by its key; a withdrawn one only when asked for. */
    public function ownership(int $id, bool $withdrawnToo = false): ?OwnershipRecord
    {
        $o = ($withdrawnToo ? LotOwner::query() : LotOwner::current())->find($id);

        return $o === null ? null : self::ownershipOf($o);
    }

    /**
     * As ownership(), the row locked until the caller's transaction commits: a module that adds a record
     * hanging off an ownership locks it before checking there is none yet, so two at once cannot both add it (#193).
     */
    public function lockOwnership(int $id): ?OwnershipRecord
    {
        $o = LotOwner::current()->lockForUpdate()->find($id);

        return $o === null ? null : self::ownershipOf($o);
    }

    /**
     * Everyone who lives in a household with the person on the day (stays included, until their expected end),
     * the person too.
     * A stay someone declared themselves and no officer has confirmed counts, on either side, only while
     * the BMS Application Policy in force on the day says declared stays count at once (#180); the policy
     * is read only when such a stay is among the rows.
     *
     * @return list<int>
     */
    public function housemateIds(int $contactId, CarbonInterface $on): array
    {
        $day = $on->toDateString();
        $households = Occupancy::current()->where('contact_id', $contactId)->countingOn($day)->select('household_id');
        $rows = Occupancy::current()->whereIn('household_id', $households)->countingOn($day)
            ->get(['contact_id', 'household_id', 'self_declared']);

        if ($rows->contains('self_declared', true) && ! OwnStays::declaredCountOn($this->settings, $day)) {
            $rows = $rows->where('self_declared', false);
            $mine = $rows->where('contact_id', $contactId)->pluck('household_id')->all();
            $rows = $rows->whereIn('household_id', $mine);
        }

        return $rows->pluck('contact_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Everyone who lived at Bend on the day, or on some day from $on to $to: a home that ran then (a visit or a
     * house-sit is not one). A home someone declared themselves counts only as housemateIds() says such a stay
     * counts, by the policy on the last day (#180, #417).
     *
     * @return list<int>
     */
    public function residentIds(CarbonInterface $on, ?CarbonInterface $to = null): array
    {
        $day = ($to ?? $on)->toDateString();
        $rows = Occupancy::current()->homes()->livingBetween($on->toDateString(), $day)->get(['contact_id', 'self_declared']);
        if ($rows->contains('self_declared', true) && ! OwnStays::declaredCountOn($this->settings, $day)) {
            $rows = $rows->where('self_declared', false);
        }

        return $rows->pluck('contact_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Whoever lived on a lot, in any role, or owned one on some day from $from to $to (#452).
     *
     * @return list<int>
     */
    public function livingOrOwningIds(CarbonInterface $from, CarbonInterface $to): array
    {
        $ids = [
            ...array_map(fn (StayRecord $stay): int => $stay->contactId, $this->staysBetween($from, $to)),
            ...array_map(fn (OwnershipRecord $owner): int => $owner->contactId, $this->ownershipsBetween($from, $to)),
        ];

        return array_values(array_unique($ids));
    }

    /** @internal The record of a lot, for Register's own page slots; other modules read through the methods above. */
    public static function lotOf(Lot $l): LotRecord
    {
        return new LotRecord($l->id, (string) $l->lot_no);
    }

    /** @internal The record of a household, for Register's own page slots; other modules read through the methods above. */
    public static function householdOf(Household $h): HouseholdRecord
    {
        return new HouseholdRecord($h->id, (int) $h->lot_id, (string) $h->label);
    }

    /** @internal The record of an ownership, for Register's own events and page slots; other modules read through the methods above. */
    public static function ownershipOf(LotOwner $o): OwnershipRecord
    {
        return new OwnershipRecord($o->id, (int) $o->lot_id, (int) $o->contact_id,
            self::day($o->owned_from), self::lastDay($o->owned_to), (bool) $o->receives_invoice);
    }

    /** @internal The record of an occupancy, for Register's own events and page slots; other modules read through the methods above. */
    public static function stayOf(Occupancy $o): StayRecord
    {
        return new StayRecord($o->id, (int) $o->contact_id, (int) $o->household_id, (string) $o->role,
            self::day($o->moved_in), self::lastDay($o->moved_out), (bool) $o->receives_bills, ! $o->isStay());
    }

    private static function day(CarbonInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date instanceof CarbonInterface ? $date->toDateString() : substr($date, 0, 10))->startOfDay();
    }

    /** The last day there, from the register's first day no longer there. */
    private static function lastDay(CarbonInterface|string|null $firstDayGone): ?CarbonImmutable
    {
        return $firstDayGone === null ? null : self::day($firstDayGone)->subDay();
    }
}
