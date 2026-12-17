<?php

namespace Modules\Register\Occupancy;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\Events\PersonMovedIn;
use Modules\Register\Api\MoveInChecks;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Occupancy;

/**
 * The rules for moving people in and out of a household, withdrawing a stay and recording a
 * household's managing agent. The officers' pages and the owners' pages both use them. Callers check who may act
 * and validate the request; the work after that is here. Dates are Bend local dates.
 */
class Moves
{
    public function __construct(private readonly Agencies $agencies, private readonly MoveInChecks $checks) {}

    /**
     * Move a person in. $data holds either contact_id, or first_name, last_name, email, phone and
     * address_for_service for a new person; plus role, moved_in, expected_until and household_agency
     * (optional: a listed agency's id; offered only while the household has no managing agent on the moving-in date).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Occupancy, 1: Collection<int, string>, 2: bool} the stay, the homes left, and whether a final account was raised
     */
    public function moveIn(Household $household, array $data, bool $moveOutElsewhere): array
    {
        // Moving in is stopped, never defaulted, when another module's setting for the date is missing.
        if (($error = $this->settingErrorFor($data['moved_in'])) !== null) {
            throw ValidationException::withMessages(['setting' => $error]);
        }

        $today = $this->today();

        return DB::transaction(function () use ($data, $household, $moveOutElsewhere, $today) {
            // One move-in per household at a time, so two at once cannot both take the bill tick. Read again
            // under the lock, so a household withdrawn a moment ago takes nobody in (#193).
            Household::current()->lockForUpdate()->findOrFail($household->id);
            $leftFrom = collect();
            $raised = false;
            if (! empty($data['contact_id'])) {
                // The person is locked too: their stays in other households are checked below, and a
                // second move-in of them elsewhere waits here (#193).
                $person = Contact::current()->people()->lockForUpdate()->findOrFail($data['contact_id']);
                $alreadyHere = Occupancy::current()
                    ->where('contact_id', $person->id)
                    ->where('household_id', $household->id)
                    ->whereNull('moved_out')
                    ->lockForUpdate()
                    ->exists();
                if ($alreadyHere) {
                    throw ValidationException::withMessages(['contact_id' => $person->name.' already lives here.']);
                }
                $this->refuseOverlaps($person, $household, $data);
                [$leftFrom, $raised] = $this->leaveOtherHomes($person, $household, $data, $moveOutElsewhere, $today);
            } else {
                $person = new Contact;
                $person->first_name = trim($data['first_name']);
                $person->last_name = trim($data['last_name']);
                $email = $this->blankToNull($data['email'] ?? null);
                // No log-in, so it may share an email with another contact. Kept in lower case, as log-ins are.
                $person->email = $email === null ? null : Str::lower($email);
                $person->phone = $this->blankToNull($data['phone'] ?? null);
                $person->address_for_service = $this->blankToNull($data['address_for_service'] ?? null);
                $person->login = LoginKind::None;
                $person->save();
            }

            $occupancy = new Occupancy;
            $occupancy->contact_id = $person->id;
            $occupancy->household_id = $household->id;
            $occupancy->role = $data['role'];
            $occupancy->moved_in = $data['moved_in'];
            $occupancy->expected_until = $this->blankToNull($data['expected_until'] ?? null);
            $occupancy->save();

            $agencyId = $this->blankToNull($data['household_agency'] ?? null);
            if ($agencyId !== null) {
                $agency = $this->agencies->listed($agencyId);
                if ($agency === null) {
                    throw ValidationException::withMessages(['household_agency' => 'Choose an agency from the list.']);
                }
                // A record from the same date, even a "none", would clash; one in force with an agent is not ours to replace here.
                $sameDate = HouseholdAgent::current()->where('household_id', $household->id)->whereDate('applies_from', $data['moved_in'])->exists();
                if ($sameDate || $household->fresh()->load('agents')->agentOn($data['moved_in'])?->agent_contact_id !== null) {
                    throw ValidationException::withMessages(['household_agency' => 'This household already has a managing agent. Change it on the lot page.']);
                }
                $this->recordHouseholdAgent($household, $agency, $data['moved_in']);
            }

            PersonMovedIn::dispatch(RegisterReader::stayOf($occupancy));

            return [$occupancy->setRelation('contact', $person), $leftFrom, $raised];
        }, 3);
    }

    /**
     * End an open stay on a date.
     *
     * @return array{0: Occupancy, 1: bool} the stay, and whether a final account was raised
     */
    public function moveOut(int $occupancyId, string $movedOut, ?string $notes): array
    {
        $today = $this->today();

        return DB::transaction(function () use ($occupancyId, $movedOut, $notes, $today) {
            $fresh = Occupancy::current()->lockForUpdate()->whereNull('moved_out')->findOrFail($occupancyId);
            $raised = $fresh->endOn($movedOut, $today, $this->blankToNull($notes));

            return [$fresh, $raised];
        }, 3);
    }

    /**
     * A stay running longer, or shorter, than planned: its expected end moves (#325). Only a stay that has not
     * ended; the change is an audited save of the occupancy, and nothing is withdrawn.
     */
    public function changeExpectedEnd(int $occupancyId, string $expectedUntil): Occupancy
    {
        return DB::transaction(function () use ($occupancyId, $expectedUntil) {
            $fresh = Occupancy::current()->with(['contact', 'household'])->whereNull('moved_out')->lockForUpdate()->findOrFail($occupancyId);
            abort_unless($fresh->isStay(), 404);
            $fresh->expected_until = $expectedUntil;
            $fresh->save();

            return $fresh;
        }, 3);
    }

    /** The stay, and its final account if one is still open, are withdrawn together. */
    public function withdrawStay(int $occupancyId, string $reason): Occupancy
    {
        return DB::transaction(function () use ($occupancyId, $reason) {
            $fresh = Occupancy::current()->with(['contact', 'household'])->lockForUpdate()->findOrFail($occupancyId);
            $open = FinalAccount::current()->where('occupancy_id', $fresh->id)->whereNull('done_on')->lockForUpdate()->get();
            foreach ($open as $final) {
                $final->withdraw($reason);
            }
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);
    }

    /**
     * Record the household's managing agent (an agency) from a date; null means none from then. A new record ends the
     * one before it, which is not changed. Refused when the household already has a record from that date.
     */
    public function recordHouseholdAgent(Household $household, ?Contact $agency, string $from): HouseholdAgent
    {
        return DB::transaction(function () use ($household, $agency, $from) {
            // One record at a time per household, so two at once cannot both take the same date.
            Household::query()->lockForUpdate()->findOrFail($household->id);
            if (HouseholdAgent::current()->where('household_id', $household->id)->whereDate('applies_from', $from)->exists()) {
                throw ValidationException::withMessages(['applies_from' => 'This household already has a managing agent from that date. Withdraw it first.']);
            }

            $record = new HouseholdAgent;
            $record->household_id = $household->id;
            $record->agent_contact_id = $agency?->id;
            $record->applies_from = $from;
            $record->save();

            return $record;
        }, 3);
    }

    /** Why a move-in on this date cannot go ahead, as another module sees it (MoveInChecks); null when nothing stops it. */
    public function settingErrorFor(string $movedIn): ?string
    {
        return $this->checks->problemOn($this->day($movedIn));
    }

    /** A move-in may be typed ahead, but at most a year ahead: further than that is a typo in the year. */
    public function latestMoveIn(): string
    {
        return BendDate::now()->addYearNoOverflow()->toDateString();
    }

    public function today(): string
    {
        return BendDate::todayString();
    }

    /** The Bend local date as a moment, today when none is given. */
    public function day(?string $date): CarbonInterface
    {
        $date = trim((string) $date);

        return $this->isDate($date)
            ? BendDate::startOf($date)
            : BendDate::now();
    }

    public function isDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /**
     * Someone who moves into a new home leaves the one they live in now. Without the editor's say-so
     * this stops with a warning, so nobody lives in two homes by mistake; with it, each other home ends
     * on the moving-in date, raising its final account as any move-out does. A visit or house-sit, on
     * either side, is no reason to stop: people stay elsewhere while keeping their home.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: Collection<int, string>, 1: bool} the homes left, and whether a final account was raised
     */
    private function leaveOtherHomes(Contact $person, Household $household, array $data, bool $confirmed, string $today): array
    {
        $incoming = new Occupancy(['role' => $data['role'], 'expected_until' => $this->blankToNull($data['expected_until'] ?? null)]);
        if ($incoming->isStay()) {
            return [collect(), false];
        }

        $homes = Occupancy::current()->with('household.lot')
            ->where('contact_id', $person->id)
            ->where('household_id', '!=', $household->id)
            ->whereNull('moved_out')
            ->lockForUpdate()
            ->get()
            ->reject(fn (Occupancy $o) => $o->isStay());
        if ($homes->isEmpty()) {
            return [collect(), false];
        }

        $where = $homes->map(fn (Occupancy $o) => "{$o->household->label} (Lot {$o->household->lot->lot_no})")->implode(' and ');
        if (! $confirmed) {
            throw ValidationException::withMessages(['lives_elsewhere' => "{$person->name} already lives in {$where}."]);
        }

        $on = $data['moved_in'];
        if ($on > $today) {
            throw ValidationException::withMessages(['lives_elsewhere' => "{$person->name} already lives in {$where}. A move-out cannot be dated in the future, so record this move once they have moved."]);
        }
        $raised = false;
        foreach ($homes as $home) {
            if ($on < $home->moved_in->toDateString()) {
                throw ValidationException::withMessages(['lives_elsewhere' => "{$person->name} moved into {$home->household->label} on {$home->moved_in->toDateString()}, after this moving-in date."]);
            }
            $raised = $home->endOn($on, $today, "Moved to {$household->label}.") || $raised;
        }

        return [$homes->map(fn (Occupancy $o) => $o->household->label)->values(), $raised];
    }

    /**
     * Nobody is a home resident of two households on the same day, nor stays twice in one household at once
     * (#185). The new stay runs open from its moving-in date, so an ended stay overlaps it when it ends after
     * that date. Open homes elsewhere are left to leaveOtherHomes(), which ends them on the moving-in date.
     * Visits and house-sits elsewhere may overlap a home. Called under the household lock; the person's
     * stays are locked too.
     *
     * @param  array<string, mixed>  $data
     */
    private function refuseOverlaps(Contact $person, Household $household, array $data): void
    {
        $from = $data['moved_in'];
        $incoming = new Occupancy(['role' => $data['role'], 'expected_until' => $this->blankToNull($data['expected_until'] ?? null)]);

        $clash = Occupancy::current()->with('household.lot')
            ->where('contact_id', $person->id)
            ->whereNotNull('moved_out')->where('moved_out', '>', $from)
            ->where(fn ($q) => $incoming->isStay()
                ? $q->where('household_id', $household->id)
                : $q->where('household_id', $household->id)->orWhere(fn ($q) => $q->homes()))
            ->orderBy('moved_in')->lockForUpdate()->first();
        if ($clash !== null) {
            $where = "{$clash->household->label} (Lot {$clash->household->lot->lot_no})";
            throw ValidationException::withMessages(['contact_id' => "{$person->name} lived in {$where} until {$clash->moved_out->toDateString()}, after this moving-in date. Check the dates, or ask whoever keeps the register."]);
        }
    }

    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
