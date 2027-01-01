<?php

namespace Modules\Register\Import;

use Modules\Core\Access\LoginKind;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\OldBmsImporter;
use Modules\Core\Import\PeopleImporter;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use RuntimeException;

/**
 * The old BMS's lots, owners, households and occupants into the register, and the log-ins of the people
 * who own or live on a lot on the import day. Old end dates are the last day; the register's are the
 * first day after, so each gains a day.
 */
class RegisterImporter implements OldBmsImporter
{
    private const FILES = [
        'lots' => ['id', 'lot_number', 'households_count', 'unit_entitlement'],
        'lot_owners' => ['id', 'lot_id', 'user_id', 'd_start', 'd_end', 'address1', 'address2', 'town', 'postcode', 'state', 'country', 'notes'],
        'households' => ['id', 'lot_id', 'streetnumber', 'is_chl'],
        'occupants' => ['id', 'household_id', 'user_id', 'd_start', 'd_end'],
    ];

    private const ADDRESS = ['address1', 'address2', 'town', 'postcode', 'state', 'country'];

    public function check(OldBmsData $data, ImportReport $report): void
    {
        if (Lot::query()->current()->exists() || LotOwner::query()->current()->exists() || Occupancy::query()->current()->exists()) {
            $report->problem('The register is not empty: it already holds lots, owners or occupancies. The import needs an empty register.');
        }

        $sound = true;
        foreach (self::FILES as $file => $columns) {
            $sound = $data->require($file, $columns, $report) && $sound;
        }
        if (! $sound) {
            return;
        }

        // people.csv is PeopleImporter's to report on; its ids are checked here only when it can be read.
        $peopleSound = $data->require('people', ['id', 'is_group', 'first_name', 'last_name', 'email'], new ImportReport);
        $people = $peopleSound ? $this->ids($data->rows('people')) : null;
        $groupUsers = $peopleSound ? $this->ids(array_filter($data->rows('people'), PeopleImporter::isGroupUser(...))) : [];
        $lots = $this->ids($data->rows('lots'));
        $households = $this->ids($data->rows('households'));
        $lotNumbers = [];

        $noEntitlement = 0;
        foreach ($data->rows('lots') as $row) {
            $lotNumbers[$row['id']] = $row['lot_number'];
            $this->checkLot($row, $report);
            if (trim((string) $row['unit_entitlement']) === '') {
                $noEntitlement++;
            }
        }
        if ($noEntitlement > 0) {
            $report->warning('lots.csv has '.($noEntitlement === 1 ? '1 lot' : "{$noEntitlement} lots")
                .' with no unit entitlement: '.($noEntitlement === 1 ? 'it is' : 'they are').' imported with 0. Set each on its lot page afterwards.');
        }

        $today = BendDate::todayString();
        $currentOwners = [];
        $openOwners = [];
        $onToday = [];
        foreach ($data->rows('lot_owners') as $row) {
            $what = "lot_owners.csv owner {$row['id']}";
            $this->checkReference($what, $row['lot_id'], 'lot', $lots, 'lots.csv', $report);
            $this->checkUser($what, $row, $people, $groupUsers, $report);
            if ($this->checkDates($what, $row, $report) && $this->wasOn($row, $today)) {
                $currentOwners[$row['lot_id']] = ($currentOwners[$row['lot_id']] ?? 0) + 1;
                $onToday[trim((string) $row['user_id'])] = true;
                if (trim((string) $row['d_end']) === '') {
                    $openOwners[$row['lot_id']] = true;
                }
            }
        }

        foreach ($data->rows('households') as $row) {
            $what = "households.csv household {$row['streetnumber']} (id {$row['id']})";
            $this->checkReference($what, $row['lot_id'], 'lot', $lots, 'lots.csv', $report);
            $label = trim((string) $row['streetnumber']);
            if ($label === '') {
                $report->problem("households.csv household {$row['id']} has no street number.");
            } elseif (mb_strlen($label) > 60) {
                $report->problem("{$what} has a street number longer than 60 characters.");
            }
        }

        if ($peopleSound) {
            $this->checkOrganisations($data, $lotNumbers, $today, $report);
        }

        foreach ($data->rows('occupants') as $row) {
            $what = "occupants.csv occupant {$row['id']}";
            $this->checkReference($what, $row['household_id'], 'household', $households, 'households.csv', $report);
            $this->checkUser($what, $row, $people, $groupUsers, $report);
            if ($this->checkDates($what, $row, $report) && $this->wasOn($row, $today)) {
                $onToday[trim((string) $row['user_id'])] = true;
            }
        }

        foreach ($data->rows('lots') as $row) {
            $count = $currentOwners[$row['id']] ?? 0;
            if ($count > 1) {
                $report->warning("lots.csv lot {$row['lot_number']} (id {$row['id']}) has {$count} current owners: the longest-standing (the lowest id on a tie) will receive the invoices.");
            }
            // Only an ownership without an end receives the invoices when it is saved (LotOwner's saving hook).
            if ($count > 0 && ! isset($openOwners[$row['id']])) {
                $report->warning("lots.csv lot {$row['lot_number']} (id {$row['id']}) has current owners, but every ownership has an end date: nobody will receive its invoices until one is ticked by hand.");
            }
        }

        $this->checkReadOnly($data, $onToday, $report);
    }

    /**
     * Says what becomes of each lot with a household marked is_chl: its owner comes in as an organisation, or why not.
     *
     * @param  array<string, ?string>  $lotNumbers  lot number by old lot id
     */
    private function checkOrganisations(OldBmsData $data, array $lotNumbers, string $today, ImportReport $report): void
    {
        $organisations = $this->organisations($data, $today);
        foreach ($organisations as $userId => $lots) {
            if ($lots === []) {
                $report->warning("people.csv user {$userId} owns a lot, never lived on one and has no last name: imported as an organisation, with no log-in. Name the person Bend writes to on its contact page.");

                continue;
            }
            $names = implode(', ', array_map(fn (int|string $id): string => (string) ($lotNumbers[$id] ?? $id), $lots));
            $report->warning("people.csv user {$userId} owns what is marked is_chl (lot {$names}): imported as an organisation, with no log-in. Name the person Bend writes to on its contact page.");
        }
        $settled = array_merge([], ...array_values($organisations));
        foreach ($data->rows('households') as $row) {
            if ($row['is_chl'] === '1' && ! in_array((string) $row['lot_id'], $settled, true)) {
                $lot = $lotNumbers[$row['lot_id']] ?? $row['lot_id'];
                $report->warning("households.csv household {$row['streetnumber']} (id {$row['id']}) on lot {$lot} is marked is_chl, but nobody owns the lot today who could be an organisation: set it up as an organisation lot by hand.");
            }
        }
    }

    /**
     * The organisations of the old BMS, which kept them as people: whoever owns a lot with a household marked is_chl
     * on the day, with a name, and never lived on a lot (#449); and whoever owns any lot then, never lived on one and
     * has no last name (#451). Someone who is a contact with a log-in already, such as
     * the admin, stays a person.
     *
     * @return array<int|string, list<string>> old user id => the old ids of their lots with a household marked is_chl
     */
    private function organisations(OldBmsData $data, string $today): array
    {
        $marked = [];
        foreach ($data->rows('households') as $row) {
            if ($row['is_chl'] === '1') {
                $marked[(string) $row['lot_id']] = true;
            }
        }
        $possible = [];
        $noLastName = [];
        foreach ($data->rows('people') as $row) {
            $possible[(string) $row['id']] = ! PeopleImporter::isGroupUser($row) && self::organisationName($row) !== ''
                && ! PeopleImporter::existingPerson($row['email'] ?? null)?->hasLogin();
            $noLastName[(string) $row['id']] = trim((string) ($row['last_name'] ?? '')) === '';
        }
        foreach ($data->rows('occupants') as $row) {
            $possible[trim((string) $row['user_id'])] = false;
        }

        $organisations = [];
        foreach ($data->rows('lot_owners') as $row) {
            $userId = trim((string) $row['user_id']);
            if (! ($possible[$userId] ?? false) || ! is_string($this->day($row['d_start'])) || ! $this->wasOn($row, $today)) {
                continue;
            }
            if (isset($marked[(string) $row['lot_id']])) {
                $organisations[$userId][] = (string) $row['lot_id'];
            } elseif ($noLastName[$userId]) {
                $organisations[$userId] ??= [];
            }
        }

        return array_map(fn (array $lots): array => array_values(array_unique($lots)), $organisations);
    }

    /** @param array<string, ?string> $row */
    private static function organisationName(array $row): string
    {
        return mb_substr(trim(trim((string) ($row['first_name'] ?? '')).' '.trim((string) ($row['last_name'] ?? ''))), 0, 120);
    }

    /**
     * Who would get a log-in and the access group, but is already in a read-only group (the auditors'): rule 8
     * keeps those apart, so the write leaves their log-in and groups as they are (giveLogIns). Said in advance.
     *
     * @param  array<string, true>  $onToday  old user ids that own or live on a lot today
     */
    private function checkReadOnly(OldBmsData $data, array $onToday, ImportReport $report): void
    {
        if (! $data->require('people', ['id', 'email', 'is_active', 'is_group', 'is_deleted'], new ImportReport)) {
            return;
        }
        foreach ($data->rows('people') as $row) {
            if (! isset($onToday[trim((string) $row['id'])]) || ! PeopleImporter::mayLogIn($row)) {
                continue;
            }
            $contact = PeopleImporter::existingPerson($row['email']);
            $reader = $contact === null ? null : AccessGroup::readOnlyGroupOf($contact);
            if ($reader !== null) {
                $report->warning("people.csv user {$row['id']} is {$contact->getAttribute('name')}, who is in {$reader->name}, which only reads: the import leaves their log-in and access groups as they are.");
            }
        }
    }

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        $run->inBatches($data->rows('lots'), function (array $row) use ($report, $run) {
            $lot = new Lot;
            $lot->forceFill([
                'lot_no' => trim((string) $row['lot_number']),
                'households_count' => (int) $row['households_count'],
                // The old BMS never kept it: a blank comes in as 0, set on the lot page afterwards.
                'unit_entitlement' => trim((string) $row['unit_entitlement']) ?: '0',
            ])->save();
            $run->remember('bend_lot', (int) $row['id'], $lot);
            $report->made('lots', 1);
        });

        // Before the ownerships and the log-ins: an organisation has none.
        $organisations = $this->organisations($data, BendDate::todayString());
        $run->inBatches(array_values(array_filter($data->rows('people'), fn (array $row): bool => isset($organisations[(string) $row['id']]))), function (array $row) use ($report, $run) {
            $this->contact($run, $row['id'])->forceFill(['organisation_name' => self::organisationName($row), 'first_name' => null, 'last_name' => null])->save();
            $report->made('organisations', 1);
        });

        // The longest-standing first: the model's own saving hook gives the invoices to the first current owner.
        $run->inBatches($this->byStart($data->rows('lot_owners')), function (array $row) use ($report, $run) {
            $contact = $this->contact($run, $row['user_id']);
            $owner = new LotOwner;
            $owner->forceFill([
                'lot_id' => $this->lot($run, $row['lot_id'])->id,
                'contact_id' => $contact->id,
                'owned_from' => $this->day($row['d_start']),
                'owned_to' => $this->dayAfter($row['d_end']),
            ])->save();
            $run->remember('bend_lot_owner', (int) $row['id'], $owner);
            $report->made('lot owners', 1);
            $this->fillOwnerDetails($contact, $row);
        });

        $run->inBatches($data->rows('households'), function (array $row) use ($report, $run) {
            $household = new Household;
            $household->forceFill([
                'lot_id' => $this->lot($run, $row['lot_id'])->id,
                'label' => trim((string) $row['streetnumber']),
            ])->save();
            $run->remember('bend_household', (int) $row['id'], $household);
            $report->made('households', 1);
        });

        $run->inBatches($this->byStart($data->rows('occupants')), function (array $row) use ($report, $run) {
            $contact = $this->contact($run, $row['user_id']);
            $household = $run->find('bend_household', (int) $row['household_id']);
            if (! $household instanceof Household) {
                throw new RuntimeException("Household {$row['household_id']} of occupant {$row['id']} was not imported.");
            }
            $movedIn = (string) $this->day($row['d_start']);
            // The old BMS had no roles: whoever owned the lot on their move-in day lives there as its owner.
            $owned = LotOwner::query()->current()->where('lot_id', $household->lot_id)
                ->where('contact_id', $contact->id)->owningOn($movedIn)->exists();

            $occupancy = new Occupancy;
            $occupancy->forceFill([
                'contact_id' => $contact->id,
                'household_id' => $household->id,
                'role' => $owned ? 'owner' : 'tenant',
                'moved_in' => $movedIn,
                'moved_out' => $this->dayAfter($row['d_end']),
            ])->save();
            $run->remember('bend_household_occupant', (int) $row['id'], $occupancy);
            $report->made('occupancies', 1);
        });

        $this->giveLogIns($data, $report, $run);
    }

    /**
     * A log-in for each person who may have one and owns or lives on a lot today: no password and no
     * invitation, so they choose a password through "Forgot your password?". An existing log-in, such as
     * the system admin's, is never changed, and nobody joins the access group twice. The person running
     * the import is left alone altogether: nobody changes their own log-in or group memberships (rule 8).
     */
    private function giveLogIns(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        $contacts = [];
        foreach ($data->rows('people') as $row) {
            if (PeopleImporter::mayLogIn($row)) {
                $contact = $this->contact($run, $row['id']);
                $contacts[$contact->id] = $contact;
            }
        }

        $today = BendDate::todayString();
        $run->inBatches(array_values($contacts), function (Contact $contact) use ($report, $run, $today) {
            // An organisation never has a log-in; PeopleImporter never gives a person an organisation's contact.
            if ($contact->is($run->by) || $contact->isOrganisation()) {
                return;
            }
            $owns = LotOwner::query()->current()->where('contact_id', $contact->id)->owningOn($today)->exists();
            $lives = Occupancy::query()->current()->where('contact_id', $contact->id)->livingOn($today)->exists();
            if (! $owns && ! $lives) {
                return;
            }

            // Rule 8: a member of a read-only group joins no group that changes things. Their log-in and groups
            // stay as they are, for a system admin to settle (checkReadOnly warned of them in advance).
            $reader = AccessGroup::readOnlyGroupOf($contact);
            if ($reader !== null) {
                $report->warning("{$contact->getAttribute('name')} is in {$reader->name}, which only reads: their log-in and access groups were left as they are.");

                return;
            }
            if (! $contact->hasLogin()) {
                $contact->forceFill(['login' => LoginKind::User->value, 'active' => true])->save();
                $report->made('log-ins', 1);
            }
            if (! $run->accessGroup->members()->where('contact_id', $contact->id)->exists()) {
                $run->accessGroup->addMember($contact, $run->by);
            }
        });
    }

    /**
     * The owner's address goes to a contact that has none; the owner's notes are added to the contact's.
     *
     * @param  array<string, ?string>  $row
     */
    private function fillOwnerDetails(Contact $contact, array $row): void
    {
        if (trim((string) $contact->address) === '') {
            $lines = array_filter(array_map(fn (string $column) => trim((string) $row[$column]), self::ADDRESS), fn (string $line) => $line !== '');
            if ($lines !== []) {
                $contact->address = mb_substr(implode(', ', $lines), 0, 500);
            }
        }

        $note = trim((string) $row['notes']);
        $notes = trim((string) $contact->notes);
        if ($note !== '' && ! $this->hasLines($notes, $note)) {
            $contact->notes = $notes === '' ? $note : $notes."\n".$note;
        }

        if ($contact->isDirty()) {
            $contact->save();
        }
    }

    /** Whether every line of $note is already a whole line of $notes. */
    private function hasLines(string $notes, string $note): bool
    {
        $lines = array_map('trim', preg_split('/\R/u', $notes) ?: []);
        foreach (preg_split('/\R/u', $note) ?: [] as $line) {
            if (! in_array(trim($line), $lines, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, ?string> $row */
    private function checkLot(array $row, ImportReport $report): void
    {
        $what = "lots.csv lot {$row['lot_number']} (id {$row['id']})";
        $number = trim((string) $row['lot_number']);
        if ($number === '') {
            $report->problem("lots.csv lot {$row['id']} has no lot number.");
        } elseif (mb_strlen($number) > 20) {
            $report->problem("{$what} has a lot number longer than 20 characters.");
        }

        $count = trim((string) $row['households_count']);
        if ($count === '' || ! ctype_digit($count) || (int) $count > 255) {
            $report->problem("{$what} has a households count that is not a whole number up to 255: {$count}.");
        }

        $entitlement = trim((string) $row['unit_entitlement']);
        if ($entitlement === '') {
            // Imported as 0; the check counts these in one warning.
        } elseif (! is_numeric($entitlement)) {
            $report->problem("{$what} has a unit entitlement that is not a number: {$entitlement}.");
        } elseif ((float) $entitlement < 0) {
            $report->problem("{$what} has a negative unit entitlement: {$entitlement}.");
        } elseif ((float) $entitlement >= 1000000) {
            $report->problem("{$what} has a unit entitlement too large to keep (at most 999999.99): {$entitlement}.");
        }
    }

    /**
     * @param  array<string, ?string>  $row
     * @param  array<string, true>|null  $people  null when people.csv cannot be read
     * @param  array<string, true>  $groupUsers  the group users, which the import leaves out
     */
    private function checkUser(string $what, array $row, ?array $people, array $groupUsers, ImportReport $report): void
    {
        $id = trim((string) $row['user_id']);
        if ($id === '') {
            $report->problem("{$what} has no user.");
        } elseif (isset($groupUsers[$id])) {
            $report->problem("{$what} names group user {$id}, which the import leaves out (in the old BMS it was an access group).");
        } elseif ($people !== null && ! isset($people[$id])) {
            $report->problem("{$what} names user {$id}, who is not in people.csv.");
        }
    }

    /** @param array<string, true> $ids */
    private function checkReference(string $what, ?string $value, string $noun, array $ids, string $file, ImportReport $report): void
    {
        $id = trim((string) $value);
        if ($id === '') {
            $report->problem("{$what} has no {$noun}.");
        } elseif (! isset($ids[$id])) {
            $report->problem("{$what} names {$noun} id {$id}, which is not in {$file}.");
        }
    }

    /**
     * @param  array<string, ?string>  $row
     * @return bool whether the dates are sound
     */
    private function checkDates(string $what, array $row, ImportReport $report): bool
    {
        $start = $this->day($row['d_start']);
        $end = $this->day($row['d_end']);
        if ($start === null) {
            $report->problem("{$what} has no start date.");
        } elseif ($start === false) {
            $report->problem("{$what} has a start date that is not a date: {$row['d_start']}.");
        }
        if ($end === false) {
            $report->problem("{$what} has an end date that is not a date: {$row['d_end']}.");
        }
        if (! is_string($start) || $end === false) {
            return false;
        }
        if ($end !== null && $end < $start) {
            $report->problem("{$what} ends ({$end}) before it starts ({$start}).");

            return false;
        }

        return true;
    }

    /**
     * Whether the old row (inclusive end) runs on the day.
     *
     * @param  array<string, ?string>  $row
     */
    private function wasOn(array $row, string $day): bool
    {
        $end = $this->day($row['d_end']);

        return $this->day($row['d_start']) <= $day && ($end === null || $end >= $day);
    }

    /**
     * The day of an old date or date and time as Y-m-d: null when blank, false when it is not a date.
     */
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

    /** The day after an old inclusive end date: the register's first day no longer there. */
    private function dayAfter(?string $value): ?string
    {
        $day = $this->day($value);

        return is_string($day) ? BendDate::startOf($day)->addDay()->toDateString() : null;
    }

    /**
     * The rows by start date, then old id.
     *
     * @param  list<array<string, ?string>>  $rows
     * @return list<array<string, ?string>>
     */
    private function byStart(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => [(string) $this->day($a['d_start']), (int) $a['id']] <=> [(string) $this->day($b['d_start']), (int) $b['id']]);

        return $rows;
    }

    /**
     * @param  list<array<string, ?string>>  $rows
     * @return array<string, true>
     */
    private function ids(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row['id']] = true;
        }

        return $ids;
    }

    private function contact(ImportRun $run, ?string $oldId): Contact
    {
        $contact = $run->find('user', (int) $oldId);
        if (! $contact instanceof Contact) {
            throw new RuntimeException("User {$oldId} was not imported.");
        }

        return $contact;
    }

    private function lot(ImportRun $run, ?string $oldId): Lot
    {
        $lot = $run->find('bend_lot', (int) $oldId);
        if (! $lot instanceof Lot) {
            throw new RuntimeException("Lot {$oldId} was not imported.");
        }

        return $lot;
    }
}
