<?php

namespace Modules\WorkHours\Import;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Logins\EndLogin;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Core\Seeders\SeedGuard;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\OwnershipRecord;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Api\StayRecord;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Models\WhPeriod;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OrgDeals;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodMinter;
use Modules\WorkHours\Tasks\TaskStatus;
use RuntimeException;

/**
 * One-off, for the review on staging (#454): turns what the old-BMS import wrote before #442, #448, #449 and #451
 * into what it writes now, and leaves everything typed in since as it is. Each step finds what is left to do, so a
 * run that was cut off is finished by running it again. To be removed when the review ends.
 */
final class OldImportConversion
{
    public const STARTED = 'old_import_conversion';

    private const WITHDRAWN = 'Replaced by the conversion of the old import (#454)';

    private const DEAL_DECISION = 'Owner\'s ruling, 1 January 2027 (#449)';

    private const BILLING = ['wh.org_billing' => 'all_hours', 'wh.org_passon' => 'worked'];

    private const BATCH = 200;

    public function __construct(
        private readonly BilledPeriods $billed,
        private readonly OrgDeals $deals,
        private readonly PeriodCalendar $calendar,
        private readonly PolicyRegistry $policies,
        private readonly PolicySettings $settings,
        private readonly EndLogin $endLogin,
        private readonly RegisterReader $register,
    ) {}

    /**
     * When the import ran, from the audit trail.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function importedBetween(): array
    {
        $day = fn (string $action): ?string => AuditEntry::query()->where('action', $action)->orderByDesc('seq')->first()?->getAttribute('happened_at')?->toDateTimeString();
        $from = $day('old_bms_import_started');
        $to = $day('old_bms_import_finished');
        if ($from === null || $to === null || $to < $from) {
            throw new RuntimeException('The audit trail has no finished import of the old BMS, so there is nothing to convert.');
        }

        return [CarbonImmutable::parse($from), CarbonImmutable::parse($to)];
    }

    /** @return Collection<int, Task> the import's tasks "General" that still count and are not withdrawn */
    public function generalTasks(): Collection
    {
        return Task::query()->whereNull('withdrawn_at')->where('is_board', false)->where('name', 'General')
            ->whereIn('status', [TaskStatus::Listed, TaskStatus::Closed])
            ->whereBetween('created_at', $this->importedBetween())
            ->with('project')->orderBy('id')->get()->toBase();
    }

    /** @return Builder<Entry> the imported entries still on the task, withdrawn ones too */
    public function importedEntries(Task $task): Builder
    {
        return Entry::query()->where('task_id', $task->id)->whereBetween('created_at', $this->importedBetween());
    }

    /**
     * Who the import would bring in as an organisation now: owns a lot, never lived on one and has no last name.
     *
     * @return Collection<int, Contact>
     */
    public function peopleToConvert(Contact $by): Collection
    {
        return Contact::current()->people()->whereKeyNot($by->id)
            ->where(fn ($q) => $q->whereNull('last_name')->orWhere('last_name', ''))
            ->whereIn('id', $this->ownersToday())
            ->whereNotIn('id', $this->everLivedHere())
            ->orderBy('id')->get()->toBase();
    }

    /** @return list<int> */
    private function ownersToday(): array
    {
        $today = BendDate::today();

        return array_values(array_unique(array_map(fn (OwnershipRecord $o): int => $o->contactId, $this->register->ownershipsBetween($today, $today))));
    }

    /** @return list<int> */
    private function everLivedHere(): array
    {
        $stays = $this->register->staysBetween(CarbonImmutable::parse('1900-01-01'), BendDate::today());

        return array_values(array_unique(array_map(fn (StayRecord $s): int => $s->contactId, $stays)));
    }

    /** @return Collection<int, Contact> today's lot owners that are, or would become, organisations */
    public function organisations(Contact $by): Collection
    {
        $owners = Contact::current()->where('organisation_name', '<>', '')
            ->whereIn('id', $this->ownersToday())->orderBy('id')->get()->toBase();

        return $owners->concat($this->peopleToConvert($by))->sortBy('id')->values();
    }

    /** @return array<string, int> what was done, by noun */
    public function run(Contact $by, Contact $dealFor, string $oldRate, CarbonImmutable $newRateFrom): array
    {
        SeedGuard::refuseProduction();
        $this->importedBetween();

        $done = ['organisations' => $this->makeOrganisations($by)];
        [$done['entries moved'], $done['tasks made'], $done['General tasks withdrawn']] = $this->nameTasks($by);

        return $done + $this->correctFigures($by, $dealFor->refresh(), $oldRate, $newRateFrom);
    }

    private function makeOrganisations(Contact $by): int
    {
        $people = $this->peopleToConvert($by);
        foreach ($people as $person) {
            DB::transaction(function () use ($person, $by): void {
                ($this->endLogin)($person, $by, ' to make the contact an organisation');
                $person->forceFill(['organisation_name' => mb_substr(trim((string) $person->getAttribute('name')), 0, 120), 'first_name' => null, 'last_name' => null])->save();
            });
        }

        return $people->count();
    }

    /** @return array{0: int, 1: int, 2: int} entries moved, tasks made, General tasks withdrawn */
    private function nameTasks(Contact $by): array
    {
        $moved = 0;
        $withdrawn = 0;
        $finished = new FinishedTasks($by);
        $begun = AuditEntry::query()->where('action', self::STARTED)->orderBy('seq')->first()?->getAttribute('happened_at') ?? now();
        foreach ($this->generalTasks() as $general) {
            /** @var Project $project */
            $project = $general->project;
            // What a run that was cut off has made already.
            Task::query()->where('project_id', $project->id)->whereNull('withdrawn_at')->where('status', TaskStatus::Closed)
                ->where('closed_by', $by->id)->where('created_at', '>=', $begun)->orderBy('id')->get()->each($finished->know(...));

            $ids = $this->importedEntries($general)->orderBy('id')->pluck('id');
            foreach ($ids->chunk(self::BATCH) as $batch) {
                // One attempt: a retry would run again on tasks the rollback left looking saved.
                DB::transaction(function () use ($batch, $project, $finished, $by): void {
                    foreach (Entry::query()->whereKey($batch->all())->with('worker')->orderBy('id')->lockForUpdate()->get() as $entry) {
                        $note = $entry->getAttribute('note');
                        $finished->make($project, $note, $entry->worker ?? $by);
                        $entry->setAttribute('task_id', $finished->find($project, $note)->id);
                        $entry->save();
                    }
                }, 1);
                $moved += $batch->count();
            }
            // Hours recorded there since the import stay, and so does their task.
            if (Entry::query()->where('task_id', $general->id)->doesntExist()) {
                $general->withdraw(self::WITHDRAWN);
                $withdrawn++;
            }
        }

        return [$moved, $finished->count(), $withdrawn];
    }

    /**
     * The policy, the stored periods and the deal change what billed periods store, so their marks are withdrawn
     * first and made again at the end, each with the figures as they are then.
     *
     * @return array<string, int>
     */
    private function correctFigures(Contact $by, Contact $dealFor, string $oldRate, CarbonImmutable $newRateFrom): array
    {
        $first = CarbonImmutable::parse((string) WhPeriod::query()->min('starts_on'))->startOfDay();
        $wanted = $this->wantedVersions($oldRate, $newRateFrom);
        $hasDeal = OrgDeal::query()->current()->where('contact_id', $dealFor->id)->where('pools', true)
            ->where('from_date', '<=', $first->toDateString())->exists();

        foreach ($wanted !== [] || ! $hasDeal ? PeriodBill::query()->current()->orderBy('period_start')->get() : [] as $bill) {
            $bill->withdraw(self::WITHDRAWN);
        }
        $this->correctPolicy($wanted);
        $periods = $this->correctPeriods();
        if (! $hasDeal) {
            $this->deals->add($by, $dealFor, $first, OrgArrangement::Deal, self::DEAL_DECISION, null);
        }

        // Every period whose mark this conversion withdrew, in this run or one that was cut off.
        $starts = PeriodBill::query()->where('withdrawal_reason', self::WITHDRAWN)
            ->whereNotIn('period_start', PeriodBill::query()->current()->select('period_start'))
            ->orderBy('period_start')->pluck('period_start')->map(fn ($day): string => CarbonImmutable::parse($day)->toDateString())->unique();
        foreach ($starts as $start) {
            $this->billed->markWithLiveFigures($by, $this->calendar->containing($start));
        }

        return ['policy versions added' => count($wanted), 'periods put under another version' => $periods, 'deals added' => $hasDeal ? 0 : 1, 'periods billed again' => $starts->count()];
    }

    /**
     * The versions of the Work Contributions Policy that are missing: from each day a version takes effect, and the
     * day the rate changed, the values then in force with organisations billed as they are now, and the old rate before that day.
     *
     * @return array<string, array<string, string>> the values by the day they take effect
     */
    public function wantedVersions(string $oldRate, CarbonImmutable $newRateFrom): array
    {
        $days = PolicyVersion::query()->where('policy_id', $this->policies->row(PeriodMinter::POLICY)->id)
            ->where('status', PolicyVersion::ACCEPTED)->orderBy('in_effect_from')->get()
            ->map(fn (PolicyVersion $v): string => CarbonImmutable::parse($v->in_effect_from)->toDateString());
        $change = $newRateFrom->toDateString();
        if ($days->isEmpty() || $change <= $days->first()) {
            throw new RuntimeException('The new rate has to start after the first version of the Work Contributions Policy.');
        }

        $wanted = [];
        $added = false;
        foreach ($days->push($change)->unique()->sort()->values() as $day) {
            $now = $this->valuesOn($day);
            $target = array_merge($now, self::BILLING, $day < $change ? ['wh.rate_per_hour' => $oldRate] : []);
            // A version added for an earlier day hides nothing from a later one that has its own; the day of the
            // change has none of its own unless one was added before, so it follows whenever an earlier one is added.
            if ($target != $now || ($day === $change && $added)) {
                $wanted[$day] = $target;
                $added = true;
            }
        }

        return $wanted;
    }

    /** @return array<string, string> */
    private function valuesOn(string $day): array
    {
        $version = $this->settings->versionInForce(PeriodMinter::POLICY, $day) ?? throw new RuntimeException("No Work Contributions version is in force on {$day}.");
        $values = $version->values();
        ksort($values);

        return $values;
    }

    /** @param  array<string, array<string, string>>  $wanted */
    private function correctPolicy(array $wanted): void
    {
        DB::transaction(function () use ($wanted): void {
            foreach ($wanted as $day => $values) {
                PolicySeeding::acceptNext(PeriodMinter::POLICY, $values, $day);
                $new = $this->settings->versionInForce(PeriodMinter::POLICY, $day);
                // The version it takes the place of, from the same day.
                $replaced = PolicyVersion::query()->where('policy_id', $new?->policy_id)->where('status', PolicyVersion::ACCEPTED)
                    ->where('in_effect_from', $day)->where('id', '<', $new?->id)->get();
                foreach ($replaced as $version) {
                    $version->forceFill(['status' => PolicyVersion::WITHDRAWN, 'status_reason' => self::WITHDRAWN])->save();
                }
            }
        });
    }

    private function correctPeriods(): int
    {
        return DB::transaction(fn (): int => WhPeriod::correctingVersions(function (): int {
            $changed = 0;
            foreach (WhPeriod::query()->orderBy('starts_on')->get() as $period) {
                $version = $this->settings->versionInForce(PeriodMinter::POLICY, CarbonImmutable::parse($period->starts_on)->toDateString());
                if ($version !== null && (int) $period->policy_version_id !== (int) $version->id) {
                    $period->policy_version_id = $version->id;
                    $period->save();
                    $changed++;
                }
            }

            return $changed;
        }));
    }
}
