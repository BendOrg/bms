<?php

namespace Modules\WorkHours\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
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

        try {
            $period = $minter->periodFor(CarbonImmutable::today(config('app.timezone')));
        } catch (MissingPolicySetting|NoPeriodBefore $e) {
            // Expected before the first Work Contributions version: one line, no stack trace.
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Work-hours periods are stored through '.$period->end->toDateString().'.');

        return self::SUCCESS;
    }
}
