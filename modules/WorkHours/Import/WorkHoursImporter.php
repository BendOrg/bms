<?php

namespace Modules\WorkHours\Import;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\OldBmsImporter;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Values\Hours;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OrgDeals;
use Modules\WorkHours\Obligations\Period;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodTooFarAhead;
use Modules\WorkHours\Obligations\WorkHoursRules;
use RuntimeException;

/**
 * The old BMS's work categories, children's exemptions, work entries and billed half-years into work hours.
 * The categories become focus groups, teams, projects and tasks (CategoryPlacement, TaskPaths), and the
 * descriptions of entries filed above task level become finished tasks (FinishedTasks); an occupant
 * who did no work hours gets an exemption for the stay; each entry is saved as it was, counting in the period
 * that holds its date; and each new period the closed old periods cover is marked billed with its figures as
 * the engine works them out, as the "Mark billed" button does. Runs after the register's importer.
 */
class WorkHoursImporter implements OldBmsImporter
{
    private const FILES = [
        'work_categories' => ['id', 'parent_id', 'title'],
        'work_periods' => ['id', 'd_start', 'd_end', 'is_closed', 'monthly_person_hours'],
        'work_entries' => ['id', 'workperiod_id', 'user_id', 'attributed_user_id', 'd_date', 'hours', 'description', 'category_id', 'creator_id'],
    ];

    private const OCCUPANTS = ['id', 'user_id', 'd_start', 'd_end', 'does_workhours'];

    private const NO_CATEGORY_GROUP = 'Uncategorised';

    private const DECISION = 'Old BMS';

    /** The decision behind an imported organisation's work hours deal (#449). */
    private const DEAL_DECISION = 'Owner\'s ruling, 1 January 2027 (#449)';

    private const NOTE_LENGTH = 255;

    /** What wh_entries.hours (DECIMAL(5,2)) holds. */
    private const MAX_HOURS = 999.99;

    public function __construct(
        private readonly Groups $groups,
        private readonly PeriodCalendar $calendar,
        private readonly PolicySettings $settings,
        private readonly BilledPeriods $billed,
        private readonly OrgDeals $deals,
    ) {}

    public function check(OldBmsData $data, ImportReport $report): void
    {
        if (Entry::query()->exists()) {
            $report->problem('Work hours already holds entries. The import needs a work hours with no entries.');
        }

        $sound = true;
        foreach (self::FILES as $file => $columns) {
            $sound = $data->require($file, $columns, $report) && $sound;
        }
        $this->checkOccupants($data, $report);
        if (! $sound) {
            return;
        }

        $placement = $this->placement($data);
        foreach ($placement->problems() as $problem) {
            $report->problem("work_categories.csv: {$problem}.");
        }
        foreach ($placement->cutNames() as $cut) {
            $report->warning("work_categories.csv: {$cut}.");
        }
        $this->checkTree($data, $placement, $report);

        $old = $this->oldPeriods($data, $report);
        $this->checkEntries($data, $old, $report);
        $this->checkPeriods($old, $report);
    }

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        $placement = $this->placement($data);
        $paths = new TaskPaths($this->groups, $run->by);
        // Every category gets its place, whether or not an entry is filed under it; then each project an entry needs.
        // Each group, project and task is saved in its own short transaction, before the entries' batches.
        foreach ($data->rows('work_categories') as $row) {
            $paths->ensure($placement->nodeFor((int) $row['id']));
        }
        $entries = array_values(array_filter($data->rows('work_entries'), fn (array $row): bool => $this->counts($row)));
        foreach ($entries as $row) {
            $paths->ensure($placement->placeFor($this->category($row)));
        }
        $finished = new FinishedTasks($run->by);
        $run->inBatches($entries, function (array $row) use ($run, $paths, $placement, $finished) {
            $place = $paths->ensure($placement->placeFor($this->category($row)));
            if ($place instanceof Project) {
                $finished->make($place, $row['description'], $this->contact($run, $row['user_id']));
            }
        });
        foreach ($paths->counts() as $what => $count) {
            $report->made($what, $count);
        }
        $report->made('tasks', $finished->count());

        $exempt = array_values(array_filter($data->rows('occupants'), fn (array $row): bool => trim((string) $row['does_workhours']) === '0'));
        $run->inBatches($exempt, function (array $row) use ($report, $run) {
            $exemption = new Exemption;
            $exemption->forceFill([
                'contact_id' => $this->contact($run, $row['user_id'])->id,
                'from_date' => $this->day($row['d_start']),
                // Both ends inclusive, as the old BMS kept them.
                'to_date' => $this->day($row['d_end']) ?: null,
                'share' => 1,
                'decision_ref' => self::DECISION,
            ])->save();
            $report->made('exemptions', 1);
        });

        $run->inBatches($entries, function (array $row) use ($report, $run, $paths, $placement, $finished) {
            $worker = $this->contact($run, $row['user_id']);
            $credit = trim((string) $row['attributed_user_id']) === '' ? $worker : $this->contact($run, $row['attributed_user_id']);
            $creator = trim((string) $row['creator_id']) === '' ? null : $run->find('user', (int) $row['creator_id']);
            $place = $paths->ensure($placement->placeFor($this->category($row)));
            $task = $place instanceof Project ? $finished->find($place, $row['description']) : $place;
            if (! $task instanceof Task) {
                throw new RuntimeException("Entry {$row['id']} found no task.");
            }

            $entry = new Entry;
            $entry->forceFill([
                'worker_contact_id' => $worker->id,
                'credit_contact_id' => $credit->id,
                'task_id' => $task->id,
                'work_date' => $this->day($row['d_date']),
                'hours' => round((float) $row['hours'], 2),
                'note' => $this->note($row['description']),
                'entered_by' => $creator instanceof Contact ? $creator->id : $run->by->id,
                'count_in_period' => null,
            ])->save();
            $report->made('work entries', 1);
        });

        // Before the marks: the deal changes the figures they store, and may not start in a billed period.
        $old = $this->oldPeriods($data, new ImportReport);
        $this->recordDeals($data, $report, $run, $old);

        // After every entry is in: each mark stores the figures as they are now, in its own transaction.
        foreach ($this->toMark($old, new ImportReport) as $period) {
            $this->billed->markWithLiveFigures($run->by, $period);
            $report->made('periods marked billed', 1);
        }
    }

    /**
     * The organisation that owns the lots with households marked is_chl shares its households' hours, and has since the
     * old BMS began; another organisation has no such deal (#451). Its deal starts with the new period that holds the earliest old one (#449).
     *
     * @param  array<string, array{start:string,end:string,closed:bool,monthly:?string}>  $old
     */
    private function recordDeals(OldBmsData $data, ImportReport $report, ImportRun $run, array $old): void
    {
        if ($old === []) {
            return;
        }
        $marked = [];
        foreach ($data->rows('households') as $row) {
            $marked[(string) $row['lot_id']] = $row['is_chl'] === '1' || ($marked[(string) $row['lot_id']] ?? false);
        }
        $organisations = [];
        foreach ($data->rows('lot_owners') as $row) {
            $contact = $run->find('user', (int) $row['user_id']);
            if (($marked[(string) $row['lot_id']] ?? false) && $contact instanceof Contact && $contact->isOrganisation()) {
                $organisations[$contact->id] = $contact;
            }
        }
        $from = $this->calendar->containing(min(array_column($old, 'start')))->start;
        foreach ($organisations as $organisation) {
            $this->deals->add($run->by, $organisation, $from, OrgArrangement::Deal, self::DEAL_DECISION, null);
            $report->made('work hours deals', 1);
        }
    }

    /** The occupants' columns work hours needs; a missing file or another column is the register's to report. */
    private function checkOccupants(OldBmsData $data, ImportReport $report): void
    {
        $own = new ImportReport;
        if (! $data->require('occupants', self::OCCUPANTS, $own)) {
            foreach ($own->problems() as $problem) {
                if (str_contains($problem, 'does_workhours')) {
                    $report->problem($problem);
                }
            }
        }
    }

    /**
     * The Coordination Committee the focus groups go under: added when there is none, and a top-level category with
     * its name is the committee itself. A focus group is used again when one of its name is there; a team directly
     * under the committee with that name would stop the write.
     */
    private function checkTree(OldBmsData $data, CategoryPlacement $placement, ImportReport $report): void
    {
        $committee = $this->groups->current()->first(fn (Group $group): bool => $group->isCommittee());
        if ($committee === null) {
            $report->warning('There is no Coordination Committee yet: the import adds one, named "'.TaskPaths::COMMITTEE.'", and puts the focus groups under it.');
        }
        if ($placement->problems() !== []) {
            return;
        }

        $isCommittee = [];
        foreach ($data->rows('work_categories') as $row) {
            $title = trim((string) $row['title']);
            if (trim((string) $row['parent_id']) === '' && TaskPaths::namesCommittee($this->groups, $placement->nodeFor((int) $row['id'])->focusGroup, $committee)) {
                $isCommittee[$row['id']] = true;
                $report->warning("work_categories.csv category {$row['id']} \"{$title}\" is the Coordination Committee itself: its sub-categories become teams under it, and what was filed on it goes to its team \"".TaskPaths::COMMITTEE_TEAM.'".');
            }
        }
        if ($committee === null) {
            return;
        }

        // Compared as the write finds and adds groups (Groups::childNamed): by the database, case and accents ignored.
        $teamThere = function (string $name) use ($committee): bool {
            $found = $this->groups->childNamed($committee->id, $name);

            return $found !== null && $found->kind !== 'focus_group';
        };

        foreach ($data->rows('work_categories') as $row) {
            if (trim((string) $row['parent_id']) === '' && ! isset($isCommittee[$row['id']]) && $teamThere($placement->nodeFor((int) $row['id'])->focusGroup)) {
                $report->problem("work_categories.csv category {$row['id']} \"".trim((string) $row['title']).'" would be a focus group under the Coordination Committee, but a team there already has that name. Rename one of them first.');
            }
        }
        $uncategorised = array_filter($data->rows('work_entries'), fn (array $row): bool => $this->category($row) === null);
        if ($uncategorised !== [] && $teamThere(self::NO_CATEGORY_GROUP)) {
            $report->problem('The entries with no category go to a focus group "'.self::NO_CATEGORY_GROUP.'" under the Coordination Committee, but a team there already has that name. Rename the team first.');
        }
    }

    /**
     * The old periods with sound dates, by old id.
     *
     * @return array<string, array{start:string,end:string,closed:bool,monthly:?string}>
     */
    private function oldPeriods(OldBmsData $data, ImportReport $report): array
    {
        $periods = [];
        foreach ($data->rows('work_periods') as $row) {
            $what = "work_periods.csv period {$row['id']}";
            $start = $this->day($row['d_start']);
            $end = $this->day($row['d_end']);
            if (! is_string($start)) {
                $report->problem("{$what} has no start date, or one that is not a date: {$row['d_start']}.");
            }
            if (! is_string($end)) {
                $report->problem("{$what} has no end date, or one that is not a date: {$row['d_end']}.");
            }
            if (! is_string($start) || ! is_string($end)) {
                continue;
            }
            if ($end < $start) {
                $report->problem("{$what} ends ({$end}) before it starts ({$start}).");

                continue;
            }
            $monthly = trim((string) $row['monthly_person_hours']);
            $periods[(string) $row['id']] = [
                'start' => $start,
                'end' => $end,
                'closed' => trim((string) $row['is_closed']) === '1',
                'monthly' => is_numeric($monthly) ? $monthly : null,
            ];
        }

        return $periods;
    }

    /** @param  array<string, array{start:string,end:string,closed:bool,monthly:?string}>  $old */
    private function checkEntries(OldBmsData $data, array $old, ImportReport $report): void
    {
        // people.csv is PeopleImporter's to report on; its ids are checked here only when it can be read.
        $peopleSound = $data->require('people', ['id', 'is_group'], new ImportReport);
        $people = $peopleSound ? $this->ids($data->rows('people')) : null;
        $groupUsers = $peopleSound ? $this->ids(array_filter($data->rows('people'), PeopleImporter::isGroupUser(...))) : [];
        $groupNote = ' which the import leaves out (in the old BMS it was an access group).';
        $categories = $this->ids($data->rows('work_categories'));
        $periodIds = $this->ids($data->rows('work_periods'));

        $before = 0;
        $earliest = null;
        $misfiled = 0;
        $cut = 0;
        $cutNames = 0;
        $placement = $this->placement($data);
        $leftOut = 0;
        $noDate = 0;
        /** @var array<string, string|null> $periodOf the error of each day looked up, null when it has a period */
        $periodOf = [];

        foreach ($data->rows('work_entries') as $row) {
            $what = "work_entries.csv entry {$row['id']}";
            $user = trim((string) $row['user_id']);
            if ($user === '') {
                $report->problem("{$what} has no user.");
            } elseif (isset($groupUsers[$user])) {
                $report->problem("{$what} names group user {$user},{$groupNote}");
            } elseif ($people !== null && ! isset($people[$user])) {
                $report->problem("{$what} names user {$user}, who is not in people.csv.");
            }
            $attributed = trim((string) $row['attributed_user_id']);
            if (isset($groupUsers[$attributed])) {
                $report->problem("{$what} names attributed group user {$attributed},{$groupNote}");
            } elseif ($attributed !== '' && $people !== null && ! isset($people[$attributed])) {
                $report->problem("{$what} names attributed user {$attributed}, who is not in people.csv.");
            }
            $category = trim((string) $row['category_id']);
            if ($category !== '' && ! isset($categories[$category])) {
                $report->problem("{$what} names category {$category}, which is not in work_categories.csv.");
            }
            $period = trim((string) $row['workperiod_id']);
            if ($period !== '' && ! isset($periodIds[$period])) {
                $report->problem("{$what} names work period {$period}, which is not in work_periods.csv.");
            }

            // An entry the old BMS kept without a date counted towards no period: it is left out.
            if (! $this->hasDate($row)) {
                $noDate++;

                continue;
            }

            $hours = trim((string) $row['hours']);
            if (! is_numeric($hours)) {
                $report->problem("{$what} has hours that are not a number: {$hours}.");

                continue;
            }
            if ((float) $hours > self::MAX_HOURS) {
                $report->problem("{$what} has more hours than an entry holds (at most 999.99): {$hours}.");

                continue;
            }
            if ((float) $hours <= 0) {
                $leftOut++;

                continue;
            }

            $date = $this->day($row['d_date']);
            if (! is_string($date)) {
                $report->problem("{$what} has a date that is not a date: {$row['d_date']}.");

                continue;
            }
            if (! array_key_exists($date, $periodOf)) {
                $periodOf[$date] = $this->periodError($date);
            }
            if ($periodOf[$date] === 'before') {
                $before++;
                $earliest = $earliest === null ? $date : min($earliest, $date);
            } elseif ($periodOf[$date] !== null) {
                $report->problem("{$what} is dated {$date}: {$periodOf[$date]}");
            }
            if (isset($old[$period]) && ($date < $old[$period]['start'] || $date > $old[$period]['end'])) {
                $misfiled++;
            }
            if (mb_strlen(trim((string) $row['description'])) > self::NOTE_LENGTH) {
                $cut++;
            }
            if (FinishedTasks::isCut($row['description']) && ! $this->onTask($placement, $row)) {
                $cutNames++;
            }
        }

        if ($before > 0) {
            $report->problem($this->entries($before).' in work_entries.csv '.($before === 1 ? 'is' : 'are')
                ." dated before the first Work Contributions Policy version (the earliest on {$earliest}). Give the first version an earlier \"in effect from\" date.");
        }
        if ($misfiled > 0) {
            $report->warning($this->entries($misfiled).' in work_entries.csv '.($misfiled === 1
                ? 'is filed under an old period that does not hold its date: it counts in the period of its date.'
                : 'are filed under an old period that does not hold their date: they count in the period of their date.'));
        }
        if ($cut > 0) {
            $report->warning($cut.' '.($cut === 1 ? 'note' : 'notes').' in work_entries.csv '.($cut === 1 ? 'is' : 'are')
                .' longer than '.self::NOTE_LENGTH.' characters and '.($cut === 1 ? 'is' : 'are').' cut.');
        }
        if ($cutNames > 0) {
            $report->warning($cutNames.' '.($cutNames === 1 ? 'description' : 'descriptions').' in work_entries.csv '.($cutNames === 1 ? 'is' : 'are')
                .' longer than the '.FinishedTasks::NAME_LENGTH.' characters of a task name: the name is cut, and the note keeps the rest.');
        }
        if ($noDate > 0) {
            $report->warning($this->entries($noDate).' in work_entries.csv '.($noDate === 1 ? 'has' : 'have')
                .' no date and '.($noDate === 1 ? 'is' : 'are').' left out.');
        }
        if ($leftOut > 0) {
            $report->warning($this->entries($leftOut).' in work_entries.csv '.($leftOut === 1 ? 'has' : 'have')
                .' hours of 0 or less and '.($leftOut === 1 ? 'is' : 'are').' left out.');
        }
    }

    /** Null when the day falls in a period, 'before' for a day before the first version, else what is wrong. */
    private function periodError(string $date): ?string
    {
        try {
            $this->calendar->containing($date);

            return null;
        } catch (NoPeriodBefore) {
            return 'before';
        } catch (PeriodTooFarAhead $e) {
            return $e->getMessage();
        }
    }

    /**
     * The new periods the old ones fall in: each old period that is not exactly one new period, and each whose hours
     * differ from the policy's, is a warning; each new period to be marked billed must have ended and have billing on.
     *
     * @param  array<string, array{start:string,end:string,closed:bool,monthly:?string}>  $old
     */
    private function checkPeriods(array $old, ImportReport $report): void
    {
        foreach ($this->toMark($old, $report) as $period) {
            // Said for each period, so an import run later than meant cannot bill one nobody expected.
            $report->warning("The period {$period->label()} will be marked billed, as the old periods in it are closed.");
            if (CarbonImmutable::now()->startOfDay() <= $period->end) {
                $report->problem("The period {$period->label()} has not ended yet, but the old periods in it are all closed. It cannot be marked billed before it ends: reopen the old period, or import after it ends.");
            }
            if (! WorkHoursRules::forPeriod($period, $this->settings)->billingOn) {
                $report->problem("Billing is switched off for the period {$period->label()}, which the closed old periods would mark billed. Switch billing on for it in the Work Contributions Policy first.");
            }
        }
    }

    /**
     * The new periods to mark billed, in order. Reports, on $report, an old period before the first version and the
     * warnings on old periods that do not match the new ones.
     *
     * @param  array<string, array{start:string,end:string,closed:bool,monthly:?string}>  $old
     * @return list<Period>
     */
    private function toMark(array $old, ImportReport $report): array
    {
        $new = [];
        foreach ($old as $id => $o) {
            $what = "work_periods.csv period {$id} ({$o['start']} to {$o['end']})";
            $mine = [];
            try {
                $period = $this->calendar->containing($o['start']);
                while (true) {
                    $mine[] = $period;
                    if ($period->end->toDateString() >= $o['end']) {
                        break;
                    }
                    $period = $this->calendar->next($period);
                }
            } catch (NoPeriodBefore) {
                $report->problem("{$what} starts before the first Work Contributions Policy version. Give the first version an earlier \"in effect from\" date.");

                continue;
            } catch (PeriodTooFarAhead $e) {
                $report->problem("{$what}: {$e->getMessage()}");

                continue;
            }

            if (ClosedPeriods::misfits([$o], $mine) !== []) {
                $report->warning("{$what} is not exactly one new period: its entries count in the new periods that hold their dates.");
            }
            foreach ($mine as $period) {
                $new[$period->key()] = $period;
                $this->compareHours($what, $o['monthly'], $period, $report);
            }
        }
        ksort($new);

        $periods = array_map(fn (array $o): array => ['start' => $o['start'], 'end' => $o['end'], 'closed' => $o['closed']], array_values($old));

        return ClosedPeriods::toMark($periods, array_values($new));
    }

    /** A warning when the old period's monthly hours over a new period differ from the hours the policy owes. */
    private function compareHours(string $what, ?string $monthly, Period $period, ImportReport $report): void
    {
        if ($monthly === null) {
            $report->warning("{$what} has no monthly person hours to compare with the policy's.");

            return;
        }
        $months = $this->settings->number('wh.period_months', $period->start);
        $owed = Hours::fromFloat((float) $monthly * $months);
        $policy = WorkHoursRules::forPeriod($period, $this->settings)->hoursPerPeriod;
        if (! $owed->equals($policy)) {
            $report->warning("{$what} owed {$this->number((float) $monthly)} hours a month, {$this->number($owed->toFloat())} a period, but the policy owes "
                ."{$this->number($policy->toFloat())} a period: the new figures for {$period->label()} differ from the old BMS.");
        }
    }

    private function placement(OldBmsData $data): CategoryPlacement
    {
        return new CategoryPlacement(array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'parent_id' => trim((string) $row['parent_id']) === '' ? null : (int) $row['parent_id'],
            'title' => (string) $row['title'],
        ], $data->rows('work_categories')));
    }

    /**
     * Whether the entry is filed on a category that is a task; false for one that cannot be placed, a problem of its own.
     *
     * @param  array<string, ?string>  $row
     */
    private function onTask(CategoryPlacement $placement, array $row): bool
    {
        try {
            return $placement->placeFor($this->category($row))->task !== null;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @param  array<string, ?string>  $row */
    private function category(array $row): ?int
    {
        return trim((string) $row['category_id']) === '' ? null : (int) $row['category_id'];
    }

    /**
     * Whether the entry is imported: a date and hours above 0 (the check counts the rest as left out).
     *
     * @param  array<string, ?string>  $row
     */
    private function counts(array $row): bool
    {
        return $this->hasDate($row) && is_numeric(trim((string) $row['hours'])) && (float) $row['hours'] > 0;
    }

    /** @param array<string, ?string> $row */
    private function hasDate(array $row): bool
    {
        return trim((string) $row['d_date']) !== '';
    }

    /** The description as the note: blank is none, longer than the column is cut with an ellipsis. */
    private function note(?string $description): ?string
    {
        $note = trim((string) $description);
        if ($note === '') {
            return null;
        }

        return mb_strlen($note) > self::NOTE_LENGTH ? Str::limit($note, self::NOTE_LENGTH - 1, '…') : $note;
    }

    /** The day of an old date or date and time as Y-m-d: null when blank, false when it is not a date. */
    private function day(?string $value): string|false|null
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $value, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return false;
        }

        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     * @return array<string, true>
     */
    private function ids(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[trim((string) $row['id'])] = true;
        }

        return $ids;
    }

    private function entries(int $count): string
    {
        return $count.' '.($count === 1 ? 'entry' : 'entries');
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function contact(ImportRun $run, ?string $oldId): Contact
    {
        $contact = $run->find('user', (int) $oldId);
        if (! $contact instanceof Contact) {
            throw new RuntimeException("User {$oldId} was not imported.");
        }

        return $contact;
    }
}
