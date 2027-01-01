<?php

namespace Modules\WorkHours\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Models\Contact;
use Modules\Core\Values\Hours;
use Modules\Register\Api\HouseholdRecord;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Api\StayRecord;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\Period;

/**
 * Which tasks each household did in a period, and who in it did them (#444). It names people, so only those with
 * view-wh-households see it.
 *
 * Hours belong to people, not households (ruling of 16 Dec 2026). An entry is listed under the household the person
 * it counts for lived in on the day of the work, a home before a stay, so it is never listed twice; those of people
 * who lived in none that day are listed together. Only hours that count are here, as in PeriodTasks.
 */
final readonly class HouseholdTasks
{
    /**
     * @param  list<HouseholdLine>  $households  in lot order, each lot's by label
     * @param  ?HouseholdLine  $elsewhere  the hours of people who lived in no household; null when there are none
     */
    private function __construct(public array $households, public ?HouseholdLine $elsewhere) {}

    public static function for(Period $p, RegisterReader $register): self
    {
        $entries = PeriodEntries::query($p)
            ->with(['task.project.group.parent', 'creditTo'])
            ->orderBy('work_date')->orderBy('id')->get()
            ->filter(fn (Entry $entry): bool => self::counts($entry))
            ->values()->toBase();

        $lots = collect($register->lots())->keyBy('id');
        $households = $register->households($lots->keys()->all());

        // An entry carried into the period was worked before it, so the stays are read from the first work day on.
        $days = $entries->map(fn (Entry $entry): string => PeriodEntries::workDay($entry));
        $from = min([$p->start->toDateString(), ...$days->all()]);
        $to = max([$p->end->toDateString(), ...$days->all()]);
        $stays = collect($register->staysBetween(CarbonImmutable::parse($from), CarbonImmutable::parse($to), array_keys($households)));
        $staysOf = $stays->groupBy('contactId');

        $byHousehold = $entries->groupBy(fn (Entry $entry): int => self::householdOn($staysOf->get($entry->credit_contact_id) ?? collect(), PeriodEntries::workDay($entry)) ?? 0);

        // Everyone who lived there at some point in the period is listed, those who did nothing too.
        $livedIn = $stays
            ->filter(fn (StayRecord $stay): bool => $stay->from <= $p->end && ($stay->to === null || $stay->to >= $p->start))
            ->groupBy('householdId')->map(fn (Collection $stays): array => $stays->pluck('contactId')->unique()->all());
        $contacts = Contact::query()->findMany($livedIn->flatten()->unique()->all())->keyBy('id');

        // Someone with two homes in the period has their hours under one of them: the other says which (#446).
        $listedUnder = [];
        foreach ($byHousehold as $householdId => $own) {
            foreach ($householdId === 0 ? [] : $own->pluck('credit_contact_id')->unique()->all() as $contactId) {
                $listedUnder[$contactId][] = 'Lot '.$lots[$households[$householdId]->lotId]->lotNo;
            }
        }
        $listedUnder = array_map(fn (array $names): string => implode(' and ', array_unique($names)), $listedUnder);

        $lotOrder = array_flip($lots->keys()->all());
        $lines = collect($households)
            ->sort(fn (HouseholdRecord $a, HouseholdRecord $b): int => $lotOrder[$a->lotId] <=> $lotOrder[$b->lotId]
                ?: strnatcmp($a->label, $b->label) ?: $a->id <=> $b->id)
            ->map(fn (HouseholdRecord $household): HouseholdLine => self::line($household->id, $lots[$household->lotId]->lotNo, $household->label,
                $byHousehold->get($household->id) ?? collect(), $contacts->only($livedIn->get($household->id) ?? [])->values()->toBase(), $listedUnder))
            ->values()->all();

        $rest = $byHousehold->get(0);

        return new self($lines, $rest === null ? null : self::line(null, null, 'Living in no household', $rest, collect()));
    }

    /** One household's line; null when it is not a current household. */
    public function household(int $id): ?HouseholdLine
    {
        foreach ($this->households as $line) {
            if ($line->id === $id) {
                return $line;
            }
        }

        return null;
    }

    public function total(): Hours
    {
        return Hours::sum(array_map(fn (HouseholdLine $line): Hours => $line->hours, [...$this->households, ...($this->elsewhere === null ? [] : [$this->elsewhere])]));
    }

    /** The households the person lived in during the period. @return list<HouseholdLine> */
    public function homesOf(int $contactId): array
    {
        return array_values(array_filter($this->households,
            fn (HouseholdLine $line): bool => array_any($line->people, fn (PersonHours $person): bool => $person->person->id === $contactId)));
    }

    /**
     * One person's hours that count for them in the period, by task; wherever they lived.
     *
     * @return list<TaskHours>
     */
    public static function tasksOf(Period $p, Contact $person): array
    {
        return self::tasks(self::entriesOf($p, fn (Builder $q) => $q->where('credit_contact_id', $person->id)));
    }

    /**
     * The entries the person worked that count for somebody else.
     *
     * @return list<Entry>
     */
    public static function workedForOthers(Period $p, Contact $person): array
    {
        return self::entriesOf($p, fn (Builder $q) => $q->where('worker_contact_id', $person->id)->where('credit_contact_id', '!=', $person->id))->all();
    }

    /** @return Collection<int, Entry> */
    private static function entriesOf(Period $p, \Closure $whose): Collection
    {
        return PeriodEntries::query($p)->where($whose)
            ->with(['task.project.group.parent', 'worker', 'creditTo'])
            ->orderBy('work_date')->orderBy('id')->get()
            ->filter(fn (Entry $entry): bool => self::counts($entry))
            ->values()->toBase();
    }

    /**
     * Where the person lived on the day: their home before a stay, then the one they moved into last.
     *
     * @param  Collection<int, StayRecord>  $stays
     */
    private static function householdOn(Collection $stays, string $day): ?int
    {
        return $stays
            ->filter(fn (StayRecord $stay): bool => $stay->from->toDateString() <= $day && ($stay->to === null || $stay->to->toDateString() >= $day))
            ->sort(fn (StayRecord $a, StayRecord $b): int => [$b->home, $b->from, $b->id] <=> [$a->home, $a->from, $a->id])
            ->first()?->householdId;
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @param  Collection<int, Contact>  $residents
     * @param  array<int, string>  $listedUnder  by contact id, the lots their hours are listed under
     */
    private static function line(?int $id, ?string $lotNo, string $label, Collection $entries, Collection $residents, array $listedUnder = []): HouseholdLine
    {
        $people = self::people($entries);
        $worked = array_map(fn (PersonHours $person): int => $person->person->id, $people);
        foreach ($residents as $resident) {
            if (! in_array($resident->id, $worked, true)) {
                $people[] = new PersonHours($resident, Hours::zero(), 0, $listedUnder[$resident->id] ?? null);
            }
        }
        usort($people, fn (PersonHours $a, PersonHours $b): int => [$a->name, $a->person->id] <=> [$b->name, $b->person->id]);

        return new HouseholdLine($id, $lotNo, $label, self::sum($entries), $people, self::tasks($entries));
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @return list<PersonHours> most hours first
     */
    private static function people(Collection $entries): array
    {
        return array_values($entries->groupBy('credit_contact_id')
            ->map(fn (Collection $own): PersonHours => new PersonHours(self::creditedTo($own), self::sum($own), $own->count()))
            ->sort(fn (PersonHours $a, PersonHours $b): int => [$b->hours->hundredths, $a->name, $a->person->id] <=> [$a->hours->hundredths, $b->name, $b->person->id])
            ->all());
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @return list<TaskHours> most hours first
     */
    private static function tasks(Collection $entries): array
    {
        return array_values($entries->groupBy('task_id')
            ->map(fn (Collection $on): TaskHours => new TaskHours(self::taskOf($on), self::sum($on), self::people($on), array_values($on->all())))
            ->sort(fn (TaskHours $a, TaskHours $b): int => [$b->hours->hundredths, $a->task->name, $a->task->id] <=> [$a->hours->hundredths, $b->task->name, $b->task->id])
            ->all());
    }

    /** @param  Collection<int, Entry>  $entries */
    private static function sum(Collection $entries): Hours
    {
        return Hours::sum($entries->map(fn (Entry $entry): Hours => $entry->hoursValue()));
    }

    /** Hours on a declined or withdrawn task do not count, as in PeriodTasks. */
    private static function counts(Entry $entry): bool
    {
        /** @var ?Task $task */
        $task = $entry->task;

        return $task !== null && $task->counts();
    }

    /** @param  Collection<int, Entry>  $entries  one person's */
    private static function creditedTo(Collection $entries): Contact
    {
        /** @var Contact $person */
        $person = $entries->firstOrFail()->creditTo;

        return $person;
    }

    /** @param  Collection<int, Entry>  $entries  one task's */
    private static function taskOf(Collection $entries): Task
    {
        /** @var Task $task */
        $task = $entries->firstOrFail()->task;

        return $task;
    }
}
