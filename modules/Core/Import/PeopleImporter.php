<?php

namespace Modules\Core\Import;

use Modules\Core\Models\Contact;

/** people.csv of the old BMS into contacts. Nobody gets a log-in here: the register decides that later. */
class PeopleImporter implements OldBmsImporter
{
    private const COLUMNS = ['id', 'login', 'first_name', 'last_name', 'email', 'phone', 'mobile', 'is_active', 'is_group', 'is_deleted'];

    public function check(OldBmsData $data, ImportReport $report): void
    {
        if (! $data->require('people', self::COLUMNS, $report)) {
            return;
        }

        $first = [];
        foreach ($data->rows('people') as $row) {
            $this->warnIfGroup($row, $report);
            if (! self::isActivePerson($row)) {
                continue;
            }
            $email = $this->email($row);
            if ($email === null) {
                continue;
            }
            if (isset($first[$email])) {
                $report->problem("people.csv users {$first[$email]} and {$row['id']} are both active and share the email {$email}.");

                continue;
            }
            $first[$email] = $row['id'];
        }
    }

    public function write(OldBmsData $data, ImportReport $report, ImportRun $run): void
    {
        $rows = $data->rows('people');
        foreach ($rows as $row) {
            $this->warnIfGroup($row, $report);
        }

        $run->inBatches($rows, function (array $row) use ($report, $run) {
            $email = $this->email($row);
            // A group user is always a new organisation: it never takes over a person's contact. A person
            // never takes over an organisation's contact either, such as one made from a group user earlier
            // in this run with the same email: an organisation cannot have a log-in.
            $existing = ($email === null || $this->isGroup($row)) ? null : Contact::query()
                ->whereNull('withdrawn_at')
                ->whereRaw("TRIM(COALESCE(organisation_name, '')) = ''")
                ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->orderBy('id')
                ->first();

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
    private function warnIfGroup(array $row, ImportReport $report): void
    {
        if ($this->isGroup($row)) {
            $report->warning("people.csv user {$row['id']} ({$row['login']}) is a group user: imported as an organisation.");
        }
    }

    /** @param array<string, ?string> $row */
    private function isGroup(array $row): bool
    {
        return $row['is_group'] === '1';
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
     * Active, not deleted and not a group user: the people whose emails must not clash.
     *
     * @param  array<string, ?string>  $row
     */
    private static function isActivePerson(array $row): bool
    {
        return $row['is_active'] === '1' && $row['is_deleted'] !== '1' && $row['is_group'] !== '1';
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
        $values = [
            'first_name' => $this->text($row['first_name']),
            'last_name' => $this->text($row['last_name']),
            'organisation_name' => null,
            'email' => $this->email($row),
            'phone' => $this->text($row['phone']),
            'mobile' => $this->text($row['mobile']),
        ];
        if ($this->isGroup($row)) {
            $name = trim(trim((string) $row['first_name']).' '.trim((string) $row['last_name']));
            $values['organisation_name'] = $name !== '' ? $name : (string) $row['login'];
            $values['first_name'] = null;
            $values['last_name'] = null;
        }

        return $values;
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
