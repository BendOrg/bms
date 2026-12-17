<?php

namespace Modules\Register\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;

/**
 * The from and to dates of a register report, from the query string: a month back by default, swapped when
 * given the wrong way round, and cut to at most MOST_DAYS. The notes say what was changed and why.
 */
final readonly class ReportPeriod
{
    /** The longest period one page shows, counting both ends: a page-size limit, not a policy rule. */
    public const MOST_DAYS = 366;

    /** @param  list<string>  $notes */
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public array $notes,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $today = BendDate::today();

        $askedFrom = $request->query('from');
        $askedTo = $request->query('to');
        $from = self::date($askedFrom) ?? $today->subDays(30);
        $to = self::date($askedTo) ?? $today;
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        // So one request cannot read the whole trail.
        $capped = $from->lt($to->subDays(self::MOST_DAYS - 1));
        if ($capped) {
            $from = $to->subDays(self::MOST_DAYS - 1);
        }

        $shows = 'this shows '.Format::date($from).' to '.Format::date($to).'.';
        $notes = [];
        if ((self::given($askedFrom) && self::date($askedFrom) === null) || (self::given($askedTo) && self::date($askedTo) === null)) {
            $notes[] = 'A date was not understood, so '.$shows;
        }
        if ($capped) {
            $notes[] = 'A report covers at most '.self::MOST_DAYS.' days, so '.$shows;
        }

        return new self($from, $to, $notes);
    }

    /** Whether the query string gave a value at all: an empty box is not a date that was not understood. */
    private static function given(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    /** A Y-m-d date from the query string, or null when there is none or it is not a real date. */
    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1
            || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return BendDate::startOf($value);
    }
}
