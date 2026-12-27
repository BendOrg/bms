<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application as Container;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsData;
use Modules\Core\Import\OldBmsImporter;
use Modules\Core\Import\OldBmsImporters;
use Modules\Core\Import\StagingReadiness;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Throwable;

class ImportOldBms extends Command
{
    private const ENVIRONMENTS = ['local', 'staging', 'production', 'testing'];

    protected $signature = 'bms:import
        {folder : The folder holding the CSV files exported from the old BMS}
        {--as= : Email of an active system admin, who is named in the audit trail}
        {--access-group= : Key of the access group the imported log-ins join}
        {--check : Only check the files; write nothing}
        {--ready : Only say whether this server\'s settings allow the import; reads no file and no record}';

    protected $description = 'Import the old BMS from its CSV files (check first with --check)';

    public function handle(OldBmsImporters $registry, Container $container): int
    {
        // Nothing in a check or an import may send mail.
        config(['mail.default' => 'array', 'queue.default' => 'sync']);

        $setUp = new ImportReport;
        $environment = $container->environment();
        if (! in_array($environment, self::ENVIRONMENTS, true)) {
            $setUp->problem("The import does not run in the {$environment} environment; it runs in ".implode(', ', self::ENVIRONMENTS).'.');
        }
        if ($environment === 'staging') {
            StagingReadiness::safeguards($setUp);
        }
        if ($this->option('ready')) {
            return $this->ready($setUp, $environment);
        }
        $by = $this->admin($setUp);
        $group = $this->accessGroup($setUp);
        if ($setUp->hasProblems() || $by === null || $group === null) {
            $this->print($setUp);

            return self::FAILURE;
        }

        $data = new OldBmsData((string) $this->argument('folder'));
        $importers = array_map(fn (string $class): OldBmsImporter => $container->make($class), $registry->all());

        $report = $this->check($importers, $data);
        $this->print($report);
        if ($report->hasProblems()) {
            $this->error('The check found problems, so nothing was imported.');

            return self::FAILURE;
        }
        if ($this->option('check')) {
            $this->info('The check found no problems. Nothing was written.');

            return self::SUCCESS;
        }

        // The check runs again, so what is written is what was last checked.
        $recheck = $this->check($importers, $data);
        if ($recheck->hasProblems()) {
            $this->print($recheck);
            $this->error('The second check found problems, so nothing was imported.');

            return self::FAILURE;
        }

        return $this->write($importers, $data, $by, $group);
    }

    /** The answer to --ready, which the script asks before it wipes staging's database. */
    private function ready(ImportReport $setUp, string $environment): int
    {
        if ($environment !== 'production') {
            StagingReadiness::preparation($setUp);
        }
        $this->print($setUp);
        if ($setUp->hasProblems()) {
            return self::FAILURE;
        }
        $this->info('The settings are ready for the import.');

        return self::SUCCESS;
    }

    /** @param list<OldBmsImporter> $importers */
    private function check(array $importers, OldBmsData $data): ImportReport
    {
        $report = new ImportReport;
        DB::beginTransaction();
        try {
            foreach ($importers as $importer) {
                $importer->check($data, $report);
            }
        } finally {
            DB::rollBack();
        }

        return $report;
    }

    /** @param list<OldBmsImporter> $importers */
    private function write(array $importers, OldBmsData $data, Contact $by, AccessGroup $group): int
    {
        $report = new ImportReport;
        try {
            Auth::setUser($by);
            AuditTrail::record('core', 'old_bms_import_started', "{$by->auditRef()} started the import of the old BMS from the server (bms:import).");
            $run = new ImportRun($by, $group);
            foreach ($importers as $importer) {
                $importer->write($data, $report, $run);
            }
            if ($report->hasProblems()) {
                throw new \RuntimeException(implode(' ', $report->problems()));
            }
            $counts = $this->counts($report);
            AuditTrail::record('core', 'old_bms_import_finished', 'The import of the old BMS finished. '.$counts);
        } catch (Throwable $e) {
            $this->error('The import stopped part way. The database now holds part of it: rebuild the database before trying again.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->print($report);
        $this->info('The import finished.');

        return self::SUCCESS;
    }

    private function counts(ImportReport $report): string
    {
        $parts = [];
        foreach ($report->counts() as $what => $count) {
            $parts[] = "{$what}: {$count}";
        }

        return implode(', ', $parts);
    }

    private function print(ImportReport $report): void
    {
        foreach ($report->problems() as $problem) {
            $this->error($problem);
        }
        foreach ($report->warnings() as $warning) {
            $this->warn($warning);
        }
        foreach ($report->counts() as $what => $count) {
            $this->line("{$what}: {$count}");
        }
    }

    private function admin(ImportReport $report): ?Contact
    {
        $email = Str::lower(trim((string) $this->option('as')));
        if ($email === '') {
            $report->problem('Give the email of a system admin with --as.');

            return null;
        }
        $contact = Contact::current()->where('login_email', $email)->first()
            ?? Contact::current()->where('email', $email)->first();
        if ($contact === null) {
            $report->problem("No contact has the email {$email}.");

            return null;
        }
        if (! $contact->active || ! $contact->isSystemAdmin()) {
            $report->problem("The contact with the email {$email} is not an active system admin.");

            return null;
        }

        return $contact;
    }

    private function accessGroup(ImportReport $report): ?AccessGroup
    {
        $key = trim((string) $this->option('access-group'));
        $group = $key === '' ? null : AccessGroup::query()->whereNull('withdrawn_at')->where('key', $key)->first();
        if ($group === null) {
            $report->problem("No current access group has the key '{$key}'.");

            return null;
        }
        // Rule 8: a read-only group's members are in no group that changes things, and no system admin joins one.
        // The import would stop part way at the first resident it could not add.
        if ($group->read_only) {
            $report->problem("The access group '{$key}' ({$group->name}) only reads, so the imported residents cannot join it. Give the key of the group residents are meant to be in.");

            return null;
        }

        return $group;
    }
}
