<?php

namespace Modules\Core\Import;

use Modules\Core\Models\Contact;

/**
 * people.csv of the old BMS into contacts. Nobody gets a log-in here: the register decides that later. A group
 * user is left out: in the old BMS it was an access group, never a person or an organisation.
 */
class PeopleImporter implements OldBmsImporter
{
    private const COLUMNS = ['id', 'login', 'first_name', 'last_name', 'email', 'phone', 'mobile', 'is_active', 'is_group', 'is_deleted'];

    /** The contacts table's column sizes (create_contacts_tables), with the words the check uses for each. */
    private const LENGTHS = [
        'first_name' => ['a first name', 100],
        'last_name' => ['a last name', 100],
        'email' => ['an email', 255],
        'phone' => ['a phone number', 50],
        'mobile' => ['a mobile number', 50],
    ];

    public function check(OldBmsData $data, ImportReport $report): void
    {
        if (! $data->require('people', self::COLUMNS, $report)) {
            return;
        }

        // Every person row counts, deleted and inactive ones too: the write would give two rows with one
        // email one contact, merging two people's occupancies and hours. Group users are left out.
        $byEmail = [];
        foreach ($data->rows('people') as $row) {
            if (self::isGroupUser($row)) {
                $this->sayLeftOut($row, $report);

                continue;
            }
            $this->checkLengths($row, $report);
            $email = $this->email($row);
            if ($email !== null) {
                $byEmail[$email][] = (string) $row['id'];
            }
        }
        foreach ($byEmail as $email => $ids) {
            if (count($ids) > 1) {
                $last = array_pop($ids);
                $report->problem('people.csv users '.implode(', ', $ids)." and {$last} share the email {$email}: the import would make them one contact. Give each their own email in the CSV, or leave it empty.");
            }
        }
    }

    /**
     * An old value too long for its new column would stop the write part way with a database error.
     *
     * @param  array<string, ?string>  $row
     */
    private function checkLengths(array $row, ImportReport $report): void
    {
        $values = $this->values($row);
        foreach (self::LENGTHS as $column => [$label, $limit]) {
            if (mb_strlen((string) $values[$column]) > $limit) {
                $report->problem("people.csv user {$row['id']} has {$label} longer than {$limit} characters.");
            }
        }
    }

    /**
     * The person's contact from before the import with this email (compared in lower case), if any: never
     * an organisation's contact, which cannot have a log-in.
     */
    public static function existingPerson(?string $email): ?Contact
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }

        return Contact::query()
            ->whereNull('withdrawn_at')
            ->whereRaw("TRIM(COALESCE(organisation_name, '')) = ''")
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->orderBy('id')
            ->first();
    }

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        $rows = [];
        foreach ($data->rows('people') as $row) {
            if (self::isGroupUser($row)) {
                $this->sayLeftOut($row, $report);
            } else {
                $rows[] = $row;
            }
        }

        $run->inBatches($rows, function (array $row) use ($report, $run) {
            // A person never takes over an organisation's contact: an organisation cannot have a log-in.
            $existing = self::existingPerson($this->email($row));

            if ($existing !== null) {
                $this->fillBlanks($existing, $row);
                $contact = $existing;
                $report->made('contacts reused', 1);
            } else {
                $contact = new Contact;
                $contact->forceFill($this->values($row));
                $contact->save();
                $report->made('contacts', 1);
            }
            $run->remember('user', (int) $row['id'], $contact);
        });
    }

    /** @param array<string, ?string> $row */
    private function sayLeftOut(array $row, ImportReport $report): void
    {
        $report->warning("people.csv user {$row['id']} ({$row['login']}) is a group user, an access group in the old BMS: left out.");
    }

    /**
     * A group user of the old BMS: an access group, which the import leaves out. A row of another file that
     * names one is a problem for that file's importer to report.
     *
     * @param  array<string, ?string>  $row
     */
    public static function isGroupUser(array $row): bool
    {
        return trim((string) ($row['is_group'] ?? '')) === '1';
    }

    /**
     * Whether the old user may get a log-in at all: active, not deleted, not a group user, with an email.
     * The register decides the rest (owning or living on a lot on the import day).
     *
     * @param  array<string, ?string>  $row
     */
    public static function mayLogIn(array $row): bool
    {
        return self::isActivePerson($row) && trim((string) $row['email']) !== '';
    }

    /**
     * Active, not deleted and not a group user.
     *
     * @param  array<string, ?string>  $row
     */
    private static function isActivePerson(array $row): bool
    {
        return $row['is_active'] === '1' && $row['is_deleted'] !== '1' && ! self::isGroupUser($row);
    }

    /** @param array<string, ?string> $row */
    private function email(array $row): ?string
    {
        $email = mb_strtolower(trim((string) $row['email']));

        return $email === '' ? null : $email;
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, ?string>  $row
     * @return array<string, ?string>
     */
    private function values(array $row): array
    {
        return [
            'first_name' => $this->text($row['first_name']),
            'last_name' => $this->text($row['last_name']),
            'email' => $this->email($row),
            'phone' => $this->text($row['phone']),
            'mobile' => $this->text($row['mobile']),
        ];
    }

    /** @param array<string, ?string> $row */
    private function fillBlanks(Contact $contact, array $row): void
    {
        $fill = [];
        foreach ($this->values($row) as $column => $value) {
            if ($value !== null && trim((string) $contact->getAttribute($column)) === '') {
                $fill[$column] = $value;
            }
        }
        if ($fill !== []) {
            $contact->forceFill($fill)->save();
        }
    }
}
