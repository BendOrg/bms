<?php

namespace Modules\WorkHours\Obligations;

/** What a shortfall line bills for. */
enum ShortfallKind: string
{
    /** Hours not worked. */
    case HoursShort = 'hours_short';
    /** All hours an organisation's households owe (wh.org_billing all_hours). */
    case AllHoursOwed = 'all_hours_owed';
    /** A lot's share of the hours an organisation's lots were short together, under its deal (#411). */
    case PooledShort = 'pooled_short';
}
