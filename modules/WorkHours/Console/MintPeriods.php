<?php

namespace Modules\WorkHours\Console;

use Illuminate\Console\Command;
use Modules\Core\Console\NightlyWaiting;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Core\Support\BendDate;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodMinter;

/**
 * The nightly minting of work-hours periods: every period whose start date has arrived is stored
 * with the Work Contributions Policy version in force on that date. Lookups mint too, so a
 * missed night changes nothing; running it twice in a day stores nothing the second time.
 */
class MintPeriods extends Command
{
    protected $signature = 'wh:mint-periods';

    protected $description = 'Store every work-hours period that has started, with the policy version in force on its start';

    public function handle(PeriodMinter $minter, ModuleRegistry $modules): int
    {
        if (! $modules->isOn('workhours')) {
            $this->info('Work hours is switched off; no periods minted.');

            return self::SUCCESS;
        }

        // Before the first Work Contributions version is in effect there is nothing to mint: wait, not fail (#337).
        $waiting = NightlyWaiting::forFirstPolicy('wh.period_months', BendDate::today());
        if ($waiting !== null) {
            NightlyWaiting::record('wh:mint-periods', $waiting);
            $this->warn($waiting);

            return self::SUCCESS;
        }

        try {
            $period = $minter->periodFor(BendDate::today());
        } catch (MissingPolicySetting|NoPeriodBefore $e) {
            // A version is in effect but a setting is missing: a real failure, in one line, no stack trace.
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        NightlyWaiting::clear('wh:mint-periods');

        $this->info('Work-hours periods are stored through '.$period->end->toDateString().'.');

        return self::SUCCESS;
    }
}
