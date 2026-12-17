<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainCheckpoint;

class CheckAuditTrail extends Command
{
    protected $signature = 'bms:audit-check {fingerprint? : A fingerprint to look for in the chain}
        {--record-only : Note the result for the audit page and exit 0 whatever it is; the nightly run (#168)}';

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

        // The nightly run mails nobody about what it finds (docs/decisions.md, #55): the audit page shows
        // it. Only a run that cannot finish fails, and NightlyJobs mails that like any nightly job.
        return $this->option('record-only') ? self::SUCCESS : $status;
    }
}
