<?php

namespace Modules\WorkHours\Obligations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\VersionValues;
use Modules\Core\Support\BendDate;
use Modules\WorkHours\Models\WhPeriod;
use UnexpectedValueException;

/**
 * Finds the work-hours period a date falls in, storing ("minting") every missing period up to
 * it when the date is today or earlier. A period is minted with the Work Contributions Policy
 * version in force on its start date and its end follows from that version's period length.
 * Going forward it mints in order from the last stored period; going back, from the first,
 * each earlier period worked out from the version in force on the day before the later one
 * starts. With nothing stored yet, the period around the date asked about is minted first.
 *
 * Minting holds a lock on the policy's row in `policies` and checks again under it, so two
 * requests never mint the same period. The audit entries show BMS as the actor.
 */
class PeriodMinter
{
    public const POLICY = 'work-contributions';

    /** How far ahead periods are worked out; a technical bound, so a far-off date costs nothing. */
    public const MONTHS_AHEAD = 24;

    public function __construct(
        private readonly PolicySettings $settings,
        private readonly PolicyRegistry $policies,
    ) {}

    public function periodFor(CarbonImmutable $date): Period
    {
        $day = $this->day($date);
        $today = BendDate::today();

        if ($day > $today->addMonthsNoOverflow(self::MONTHS_AHEAD)) {
            throw PeriodTooFarAhead::on($day, self::MONTHS_AHEAD);
        }
        if ($day > $today) {
            return $this->future($day, $today);
        }

        return $this->stored($day) ?? $this->mintThrough($day);
    }

    /** A period not started yet: built, not stored, from the version that will be in force on its start, as known today. */
    private function future(CarbonImmutable $day, CarbonImmutable $today): Period
    {
        try {
            $period = $this->periodFor($today);
        } catch (NoPeriodBefore) {
            // The first version takes effect after today.
            $this->checkFirstVersion($day);
            $period = $this->unstored($this->anchorStart($day));
        }

        while ($day > $period->end) {
            $period = $this->unstored($period->end->addDay());
        }

        return $period;
    }

    private function mintThrough(CarbonImmutable $day): Period
    {
        $this->checkFirstVersion($day);

        return DB::transaction(function () use ($day): Period {
            $row = $this->policies->row(self::POLICY);
            Policy::query()->whereKey($row->id)->lockForUpdate()->first();

            // Another request may have minted it while this one waited for the lock.
            return $this->stored($day) ?? AuditTrail::asSystem(fn (): Period => $this->mint($day));
        });
    }

    private function mint(CarbonImmutable $day): Period
    {
        $last = WhPeriod::query()->orderByDesc('starts_on')->first();
        if ($last === null) {
            $last = $this->store($this->anchorStart($day));
        }

        if ($day > $this->start($last)) {
            while ($day > $this->end($last)) {
                $last = $this->store($this->end($last)->addDay());
            }

            return $this->toPeriod($last);
        }

        $first = WhPeriod::query()->orderBy('starts_on')->first();
        while ($day < $this->start($first)) {
            $first = $this->storeBefore($first) ?? throw NoPeriodBefore::on($day);
        }

        // Periods are stored without gaps, so the date now falls in a stored one.
        return $this->stored($day) ?? throw new LogicException('The stored work-hours periods have a gap at '.$day->toDateString().'.');
    }

    /** The start of the period around a date when nothing is stored yet, from the pattern in force on the date. */
    private function anchorStart(CarbonImmutable $day): CarbonImmutable
    {
        [$months, $starts] = $this->pattern($this->versionOn($day), $day);

        return Period::containing($day, $months, $starts)->start;
    }

    private function store(CarbonImmutable $start): WhPeriod
    {
        $version = $this->versionOn($start);
        [$months] = $this->pattern($version, $start);

        return $this->create($start, $start->addMonthsNoOverflow($months)->subDay(), $version);
    }

    /** The period before $later, or null when no version of the policy was in force then. */
    private function storeBefore(WhPeriod $later): ?WhPeriod
    {
        $end = $this->start($later)->subDay();
        $before = $this->settings->versionInForce(self::POLICY, $end);
        if ($before === null) {
            return null;
        }
        [$months] = $this->pattern($before, $end);
        $start = $this->start($later)->subMonthsNoOverflow($months);
        $version = $this->settings->versionInForce(self::POLICY, $start);
        if ($version === null) {
            return null;
        }

        return $this->create($start, $end, $version);
    }

    private function create(CarbonImmutable $start, CarbonImmutable $end, PolicyVersion $version): WhPeriod
    {
        $row = new WhPeriod;
        $row->starts_on = $start->toDateString();
        $row->ends_on = $end->toDateString();
        $row->policy_version_id = $version->id;
        $row->save();

        return $row;
    }

    private function unstored(CarbonImmutable $start): Period
    {
        [$months] = $this->pattern($this->versionOn($start), $start);

        return new Period($start, $start->addMonthsNoOverflow($months)->subDay());
    }

    /**
     * The stored periods that start on or before a day, newest first. Nothing is minted.
     *
     * @return list<Period>
     */
    public function storedFrom(CarbonImmutable $day): array
    {
        return WhPeriod::query()
            ->where('starts_on', '<=', $day->toDateString())
            ->orderByDesc('starts_on')
            ->get()
            ->map(fn (WhPeriod $row): Period => $this->toPeriod($row))
            ->values()
            ->all();
    }

    private function stored(CarbonImmutable $day): ?Period
    {
        $row = WhPeriod::query()
            ->where('starts_on', '<=', $day->toDateString())
            ->where('ends_on', '>=', $day->toDateString())
            ->first();

        return $row === null ? null : $this->toPeriod($row);
    }

    /** Stops for a date before the first accepted version, and with the missing-setting message when there is none. */
    private function checkFirstVersion(CarbonImmutable $day): void
    {
        $first = PolicyVersion::query()
            ->where('policy_id', $this->policies->row(self::POLICY)->id)
            ->where('status', PolicyVersion::ACCEPTED)
            ->min('in_effect_from');

        if ($first === null) {
            throw MissingPolicySetting::for('wh.period_months', $day->toDateString());
        }
        if ($day->toDateString() < substr((string) $first, 0, 10)) {
            throw NoPeriodBefore::on($day);
        }
    }

    private function versionOn(CarbonImmutable $day): PolicyVersion
    {
        return $this->settings->versionInForce(self::POLICY, $day)
            ?? throw MissingPolicySetting::for('wh.period_months', $day->toDateString());
    }

    /** @return array{0: int, 1: list<int>} the period length in months and the start months */
    private function pattern(PolicyVersion $version, CarbonImmutable $on): array
    {
        $values = new VersionValues($version);
        $raw = trim($values->get('wh.period_months'));
        $starts = $values->months('wh.period_starts');
        if (! ctype_digit($raw) || (int) $raw < 1 || $starts === []) {
            throw new UnexpectedValueException("The Work Contributions Policy, version {$version->number}, in force on {$on->toDateString()}, has no usable period length and starts.");
        }

        return [(int) $raw, $starts];
    }

    private function toPeriod(WhPeriod $row): Period
    {
        return new Period($this->start($row), $this->end($row), (int) $row->id, (int) $row->policy_version_id);
    }

    private function start(WhPeriod $row): CarbonImmutable
    {
        return $this->day($row->starts_on->toDateString());
    }

    private function end(WhPeriod $row): CarbonImmutable
    {
        return $this->day($row->ends_on->toDateString());
    }

    private function day(CarbonImmutable|string $date): CarbonImmutable
    {
        return $date instanceof CarbonImmutable
            ? $date->startOfDay()
            : CarbonImmutable::parse($date, BendDate::TIMEZONE)->startOfDay();
    }
}
