<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Models\IpBlock;
use Modules\Core\Security\IpGuard;

/**
 * Lifts an IP block over SSH, for when the officers themselves are blocked and nobody who is
 * still logged in can lift it on the Blocked addresses page (#78).
 */
class LiftIpBlock extends Command
{
    protected $signature = 'bms:lift-ip-block {ip : The blocked address, as shown on the Blocked addresses page or in the audit trail} {reason : Why it is lifted}';

    protected $description = 'Lift the IP block on an address, with a reason (audited)';

    public function handle(): int
    {
        $subject = IpGuard::subject((string) $this->argument('ip'));
        $reason = trim((string) $this->argument('reason'));
        if ($reason === '' || mb_strlen($reason) > 200) {
            $this->error('Give a reason for lifting the block, of up to 200 characters.');

            return self::FAILURE;
        }

        $blocks = IpBlock::query()->inForce()->where('ip_address', $subject)->get();
        if ($blocks->isEmpty()) {
            $this->error("No block is in force for {$subject}.");

            return self::FAILURE;
        }

        $blocks->each(fn (IpBlock $block) => $block->withdraw($reason));
        $this->info("The block on {$subject} is lifted.");

        return self::SUCCESS;
    }
}
