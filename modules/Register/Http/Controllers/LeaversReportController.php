<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Register\Reports\LeaversReport;
use Modules\Register\Reports\ReportPeriod;

/**
 * What the nightly leavers job did between two dates (#325), a month back by default. It names people and
 * their log-ins, so it needs view-register and view-contacts, as the group pages do (#327).
 */
class LeaversReportController extends Controller
{
    public function index(Request $request, LeaversReport $report): View
    {
        $period = ReportPeriod::fromRequest($request);

        return view('register::leavers.index', [
            'events' => $report->between($period->from, $period->to),
            'from' => $period->from,
            'to' => $period->to,
            'notes' => $period->notes,
        ]);
    }
}
