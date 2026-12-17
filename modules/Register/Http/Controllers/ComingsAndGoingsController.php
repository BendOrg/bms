<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Register\Reports\ComingsAndGoings;
use Modules\Register\Reports\ReportPeriod;

/** Who moved in and out between two dates, for whoever may view the register (view-register); a month back by default. */
class ComingsAndGoingsController extends Controller
{
    public function index(Request $request, ComingsAndGoings $report): View
    {
        $period = ReportPeriod::fromRequest($request);

        return view('register::comings-and-goings.index', [
            'movements' => $report->between($period->from, $period->to),
            'from' => $period->from,
            'to' => $period->to,
            'notes' => $period->notes,
        ]);
    }
}
