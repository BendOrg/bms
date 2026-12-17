<?php

namespace Modules\Register\Pages;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Core\Pages\Format;
use Modules\Register\Api\HouseholdRecord;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

/**
 * One household's fold on the lot page, worked out by LotPage rather than in the view (#220): who receives the
 * bills, what is owed and signed, the latest info pack, the stays in order, the managing agent now and later,
 * and where the person looking withdraws an agent record, if they may.
 */
final class HouseholdCard
{
    /** The stay that receives the household's bills today, if any. */
    public readonly ?Occupancy $payer;

    public readonly ?ElectricityAgreement $infoPack;

    /** @var Collection<int, Occupancy> current and upcoming stays first, by move-in, then the past ones */
    public readonly Collection $occupancies;

    public readonly ?HouseholdAgent $agentNow;

    /** @var Collection<int, HouseholdAgent> agent records that apply from a later date, soonest first */
    public readonly Collection $agentFuture;

    /** How many live here today. */
    public readonly int $livingNow;

    /** The household as other modules' page slots get it. */
    public readonly HouseholdRecord $record;

    /**
     * @param  list<array<string, mixed>>  $owed  each policy the bill recipient owes a signature of, with whether the version in force is signed
     * @param  Collection<int, PolicySignature>  $recorded  the signatures recorded for the household, newest first
     * @param  list<int>  $ownerWithdrawableAgents  agent records an owner may withdraw (#183)
     */
    public function __construct(
        private readonly Lot $lot,
        public readonly Household $household,
        string $today,
        public readonly array $owed,
        public readonly Collection $recorded,
        private readonly bool $officer,
        private readonly array $ownerWithdrawableAgents,
    ) {
        $this->payer = $household->occupancies->first(fn (Occupancy $o) => $o->receives_bills && $o->isCurrentHome());
        $this->infoPack = $household->electricityAgreements->whereNotNull('info_pack_given_on')
            ->sortByDesc(fn (ElectricityAgreement $r) => [self::ymd($r->info_pack_given_on), $r->id])->first();
        $this->occupancies = $household->occupancies
            ->sortBy(fn (Occupancy $o) => [$o->moved_out !== null && self::ymd($o->moved_out) <= $today ? 1 : 0, self::ymd($o->moved_in), $o->id])
            ->values();
        $this->agentNow = $household->agentOn($today);
        $this->livingNow = $household->occupancies->filter(fn (Occupancy $o) => $o->isLivingOn($today))->count();
        $this->record = RegisterReader::householdOf($household);
        $this->agentFuture = $household->agents->filter(fn (HouseholdAgent $a) => self::ymd($a->applies_from) > $today)->sortBy('applies_from');
    }

    /** A date column (cast to a date) as Y-m-d, for comparing with today. */
    public static function ymd(mixed $date): ?string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : null;
    }

    /** An officer withdraws any agent record; an owner only one that began during their ownership (#183). */
    public function mayWithdrawAgent(HouseholdAgent $record): bool
    {
        return $this->officer || in_array($record->id, $this->ownerWithdrawableAgents, true);
    }

    /** Names the managing agent record for a screen reader, in its withdraw control. */
    public function agentRecordName(HouseholdAgent $record): string
    {
        return 'the managing agent record from '.Format::date($record->getAttribute('applies_from'));
    }

    public function withdrawAgentUrl(HouseholdAgent $record): string
    {
        return $this->officer
            ? route('register.household-agents.withdraw', $record->id, false)
            : route('register.my-lots.household-agents.withdraw', ['lot' => $this->lot->id, 'agent' => $record->id], false);
    }
}
