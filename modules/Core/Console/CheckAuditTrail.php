<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainCheckpoint;
use Modules\Core\Mail\AuditTrailBroken;
use Throwable;

class CheckAuditTrail extends Command
{
    protected $signature = 'bms:audit-check {fingerprint? : A fingerprint to look for in the chain}
        {--record-only : Note the result for the audit page, mail the operations address about a problem, and exit 0; the nightly run (#168)}';

    protected $description = 'Check the audit trail chain from the first entry, list personal text wiped without a confirmed removal, and print the latest fingerprint';

    public function handle(): int
    {
        $result = ChainCheck::current(whole: true);
        $this->line($result->line());
        $this->line('Latest fingerprint: '.($result->latestHash ?? 'none'));
        $status = $result->intact ? self::SUCCESS : self::FAILURE;

        // Apart from the chain: personal text wiped with no confirmed removal behind it (#175), as the check noted it.
        $wipes = ChainCheckpoint::whole()['wipes'] ?? null;
        if ($wipes !== null) {
            $this->line($wipes);
            $status = self::FAILURE;
        }

        $fingerprint = $this->argument('fingerprint');
        if ($fingerprint !== null) {
            if (ChainCheck::contains($fingerprint)) {
                $this->line("Fingerprint {$fingerprint} is in the chain.");
            } else {
                $this->line("Fingerprint {$fingerprint} is NOT in the chain.");
                $status = self::FAILURE;
            }
        }

        if (! $this->option('record-only')) {
            return $status;
        }

        // The nightly run mails what it found to the operations address (#168, overruling #55's "mails nobody"),
        // and still succeeds: a failed run is NightlyJobs' own mail, about a job that could not finish.
        $problems = array_values(array_filter([$result->intact ? null : $result->line(), $wipes]));
        if ($problems !== []) {
            $this->report($problems);
        }

        return self::SUCCESS;
    }

    /** @param  list<string>  $lines  the check's own lines: entry and contact numbers, never personal text */
    private function report(array $lines): void
    {
        $to = (array) config('bms.ops_email');
        if ($to === []) {
            Log::error('The nightly audit trail check found a problem, and no operations address is set (BMS_OPS_EMAIL), so nobody was mailed.', ['lines' => $lines]);

            return;
        }

        try {
            Mail::to($to)->send(new AuditTrailBroken($lines, (string) config('app.env'), now()->format('Y-m-d H:i')));
        } catch (Throwable $e) {
            Log::error('The nightly audit trail check found a problem, and the mail to the operations address could not be sent.', ['lines' => $lines, 'error' => $e::class]);
        }
    }
}
