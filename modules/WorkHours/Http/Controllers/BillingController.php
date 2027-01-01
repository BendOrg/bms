<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;
use Modules\WorkHours\Reports\Billing;

/** Work hours billing: what to invoice each payer, and what organisations may invoice Bend (#467). */
class BillingController extends Controller
{
    /** The last period that has ended, which is the one to invoice; in BMS's first period, that one. */
    public function current(PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('view-wh-billing');
        $now = $calendar->containing(CarbonImmutable::now()->startOfDay());

        return redirect()->route('wh.periods.billing', ($calendar->previous($now) ?? $now)->key());
    }

    public function show(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, BilledPeriods $billed): View
    {
        Gate::authorize('view-wh-billing');
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $calculator = new ObligationCalculator($rules);
        $overview = $calculator->overview($reader->read($period, $calendar));
        $lines = $calculator->shortfall($overview);

        return view('workhours::periods.billing', [
            'period' => $period,
            'periods' => $calendar->choicesFor($period),
            'billingOn' => $rules->billingOn,
            'billing' => Billing::of($overview, $lines),
            'figures' => $billed->figures($period, fn (): array => $lines),
            'mayBill' => Gate::allows('bill-wh-periods'),
            'ended' => CarbonImmutable::now()->startOfDay() > $period->end,
        ]);
    }
}
