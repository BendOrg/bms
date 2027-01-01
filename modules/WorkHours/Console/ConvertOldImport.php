<?php

namespace Modules\WorkHours\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Import\OldImportConversion;
use RuntimeException;

/**
 * One-off, for the review on staging (#454): see OldImportConversion. On staging it runs only while the site is
 * closed, and takes a backup before it changes anything. To be removed when the review ends.
 */
class ConvertOldImport extends Command
{
    protected $signature = 'wh:convert-old-import
        {--old-rate= : The rate per hour before the change, such as 20}
        {--new-rate-from= : The first day of the rate in force now, such as 2020-07-01}
        {--deal-for= : Number of the organisation whose households share hours; asked for when left out}
        {--as= : Email of the system admin named in the audit trail; IMPORT_ADMIN_EMAIL when left out}
        {--check : Only say what it would do}';

    protected $description = 'Convert what the old-BMS import wrote before January 2027 to what it writes now (not on production)';

    public function handle(OldImportConversion $conversion, Application $app): int
    {
        // Nothing here may send mail.
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        try {
            return $this->convert($conversion, $app);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function convert(OldImportConversion $conversion, Application $app): int
    {
        if (! $app->environment(['local', 'testing', 'staging'])) {
            throw new RuntimeException('This conversion is for the review on staging. It does not run in the '.$app->environment().' environment.');
        }
        $rate = trim((string) $this->option('old-rate'));
        $from = trim((string) $this->option('new-rate-from'));
        if (! is_numeric($rate) || (float) $rate <= 0 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
            throw new RuntimeException('Give the old rate and the first day of the new one, such as --old-rate=20 --new-rate-from=2020-07-01.');
        }
        $newRateFrom = CarbonImmutable::parse($from)->startOfDay();
        $by = $this->admin();
        Auth::setUser($by);

        $dealFor = $this->dealFor($conversion, $by);
        $general = $conversion->generalTasks();
        $this->line('Imported entries on tasks called General: '.$general->sum(fn ($task): int => $conversion->importedEntries($task)->count())." (on {$general->count()} tasks)");
        foreach ($conversion->peopleToConvert($by) as $person) {
            $this->line("Becomes an organisation, without a log-in: {$person->getAttribute('name')} (number {$person->id})");
        }
        $this->line('New versions of the Work Contributions Policy, in effect from: '.(implode(', ', array_keys($conversion->wantedVersions($rate, $newRateFrom))) ?: 'none needed'));
        $this->line("Shares its households' hours from the first period: {$dealFor->getAttribute('name')} (number {$dealFor->id})");
        if ($this->option('check')) {
            $this->info('Nothing was written.');

            return self::SUCCESS;
        }

        if ($app->environment('staging') && ! $app->isDownForMaintenance()) {
            throw new RuntimeException('The site is open. Close it first with: artisan down');
        }
        if (! $this->confirm('Convert now?')) {
            $this->info('Nothing was written.');

            return self::SUCCESS;
        }
        if ($app->environment('staging') && $this->call('bms:backup') !== self::SUCCESS) {
            throw new RuntimeException('The backup failed, so nothing was converted.');
        }

        AuditTrail::record('workhours', OldImportConversion::STARTED, "{$by->auditRef()} started the conversion of the old import from the server (wh:convert-old-import).");
        foreach ($conversion->run($by, $dealFor, $rate, $newRateFrom) as $what => $count) {
            $this->line("{$what}: {$count}");
        }
        $this->info('The conversion finished.');

        return self::SUCCESS;
    }

    private function admin(): Contact
    {
        $email = Str::lower(trim((string) ($this->option('as') ?: config('bms.import_admin_email'))));
        $admin = $email === '' ? null : Contact::current()->where(fn ($q) => $q->where('login_email', $email)->orWhere('email', $email))->orderBy('id')->first();
        if ($admin === null || ! $admin->isSystemAdmin() || ! $admin->getAttribute('active')) {
            throw new RuntimeException('Give the email of an active system admin with --as, or set IMPORT_ADMIN_EMAIL in .env.');
        }

        return $admin;
    }

    private function dealFor(OldImportConversion $conversion, Contact $by): Contact
    {
        $organisations = $conversion->organisations($by)->keyBy('id');
        $number = trim((string) $this->option('deal-for'));
        if ($number === '' && $organisations->isNotEmpty() && $this->input->isInteractive()) {
            $names = $organisations->map(fn (Contact $c): string => "{$c->getAttribute('name')} (number {$c->id})")->values()->all();
            $answer = (string) $this->choice('Which organisation pays for all hours and shares them between its households?', $names);
            $number = Str::before(Str::afterLast($answer, '(number '), ')');
        }

        return $organisations->get((int) $number) ?? throw new RuntimeException('Give the number of the organisation with the deal, --deal-for. Lot owners that are or would become organisations: '
            .($organisations->map(fn (Contact $c): string => "{$c->getAttribute('name')} ({$c->id})")->implode(', ') ?: 'none').'.');
    }
}
