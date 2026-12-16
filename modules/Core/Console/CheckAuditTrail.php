<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Http\Controllers\AuditTrailController;

class CheckAuditTrail extends Command
{
    protected $signature = 'bms:audit-check {fingerprint? : A fingerprint to look for in the chain}';

    protected $description = 'Check the audit trail chain from the first entry and print the latest fingerprint';

    public function handle(): int
    {
        $result = ChainCheck::current(whole: true);
        $this->line(AuditTrailController::chainLine($result));
        $this->line('Latest fingerprint: '.($result->latestHash ?? 'none'));
        $status = $result->intact ? self::SUCCESS : self::FAILURE;

        $fingerprint = $this->argument('fingerprint');
        if ($fingerprint !== null) {
            if (ChainCheck::contains($fingerprint)) {
                $this->line("Fingerprint {$fingerprint} is in the chain.");
            } else {
                $this->line("Fingerprint {$fingerprint} is NOT in the chain.");
                $status = self::FAILURE;
            }
        }

        return $status;
    }
}
