<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Register\Reports\ComingsAndGoings;

class ComingsAndGoingsController extends Controller
{
    public function index(Request $request, ComingsAndGoings $report)
    {
        Gate::authorize('view-register');
        $today = CarbonImmutable::now('Australia/Sydney')->startOfDay();

        $from = $this->date($request->query('from')) ?? $today->subDays(30);
        $to = $this->date($request->query('to')) ?? $today;
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return view('register::comings-and-goings.index', [
            'movements' => $report->between($from, $to),
            'from' => $from,
            'to' => $to,
            'printedOn' => $today->format('j M Y'),
        ]);
    }

    /** A Y-m-d date from the query string, or null when there is none or it is not a real date. */
    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1
            || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Australia/Sydney');
    }
}
