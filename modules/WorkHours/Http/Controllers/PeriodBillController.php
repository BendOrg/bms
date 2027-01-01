<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\PeriodCalendar;

/**
 * Marks a period billed once its invoices are entered, storing the shortfall lines, and withdraws the mark (#202).
 */
class PeriodBillController extends Controller
{
    /** The mark and its withdrawal come back to the page they were pressed on: the shortfall list, or the billing page. */
    private static function page(Request $request): string
    {
        return $request->input('page') === 'billing' ? 'wh.periods.billing' : 'wh.periods.shortfall';
    }

    public function store(Request $request, string $start, PeriodCalendar $calendar, BilledPeriods $billed): RedirectResponse
    {
        Gate::authorize('bill-wh-periods');
        $period = $calendar->fromKey($start);

        $billed->markWithLiveFigures($request->user(), $period);

        return redirect()->route(self::page($request), $period->key())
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

        return redirect()->route(self::page($request), $bill->period_start->toDateString())
            ->with('status', 'The billing mark is withdrawn. The period\'s figures can change again.');
    }
}
