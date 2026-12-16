<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Settings\PolicySettings;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Obligations\PeriodFactsReader;
use Modules\WorkHours\Obligations\WorkHoursRules;

/**
 * Marks a period billed once its invoices are entered, storing the shortfall lines, and withdraws the mark (#202).
 */
class PeriodBillController extends Controller
{
    public function store(string $start, PeriodCalendar $calendar, PeriodFactsReader $reader, PolicySettings $settings, BilledPeriods $billed): RedirectResponse
    {
        Gate::authorize('bill-wh-periods');
        $period = $calendar->fromKey($start);
        $rules = WorkHoursRules::forPeriod($period, $settings);
        $calculator = new ObligationCalculator($rules);
        $lines = $rules->billingOn ? $calculator->shortfall($calculator->overview($reader->read($period, $calendar))) : [];

        $billed->mark(request()->user(), $period, $lines, $rules->billingOn);

        return redirect('/work-hours/periods/'.$period->key().'/shortfall')
            ->with('status', 'The period is marked billed. Its figures cannot change now unless the mark is withdrawn.');
    }

    public function withdraw(Request $request, PeriodBill $bill): RedirectResponse
    {
        Gate::authorize('bill-wh-periods');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the billing mark is withdrawn.', 'reason.max' => 'Keep the reason to 255 characters.'],
        );

        if ($bill->withdrawn_at === null) {
            $bill->withdraw(trim($data['reason']));
        }

        return redirect('/work-hours/periods/'.$bill->period_start->toDateString().'/shortfall')
            ->with('status', 'The billing mark is withdrawn. The period\'s figures can change again.');
    }
}
