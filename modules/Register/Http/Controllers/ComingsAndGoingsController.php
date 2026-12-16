<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\Core\Pages\Format;
use Modules\Register\Reports\ComingsAndGoings;

/** Who moved in and out between two dates, for whoever may view the register (view-register); a month back by default. */
class ComingsAndGoingsController extends Controller
{
    /** The longest period one page shows, counting both ends. */
    private const MOST_DAYS = 366;

    public function index(Request $request, ComingsAndGoings $report): View
    {
        $today = CarbonImmutable::now('Australia/Sydney')->startOfDay();

        $askedFrom = $request->query('from');
        $askedTo = $request->query('to');
        $from = $this->date($askedFrom) ?? $today->subDays(30);
        $to = $this->date($askedTo) ?? $today;
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        // A page-size limit, so one request cannot read the whole trail; not a policy rule.
        $capped = $from->lt($to->subDays(self::MOST_DAYS - 1));
        if ($capped) {
            $from = $to->subDays(self::MOST_DAYS - 1);
        }

        $shows = 'this shows '.Format::date($from).' to '.Format::date($to).'.';
        $notes = [];
        if (($this->given($askedFrom) && $this->date($askedFrom) === null) || ($this->given($askedTo) && $this->date($askedTo) === null)) {
            $notes[] = 'A date was not understood, so '.$shows;
        }
        if ($capped) {
            $notes[] = 'A report covers at most '.self::MOST_DAYS.' days, so '.$shows;
        }

        return view('register::comings-and-goings.index', [
            'movements' => $report->between($from, $to),
            'from' => $from,
            'to' => $to,
            'notes' => $notes,
            'printedOn' => Format::date($today),
        ]);
    }

    /** Whether the query string gave a value at all: an empty box is not a date that was not understood. */
    private function given(mixed $value): bool
    {
        return $value !== null && $value !== '';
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
