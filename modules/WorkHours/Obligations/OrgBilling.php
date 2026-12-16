<?php

namespace Modules\WorkHours\Obligations;

/** The setting wh.org_billing: how work for a lot an organisation owns is billed. */
enum OrgBilling: string
{
    case AllHours = 'all_hours';
    case Shortfall = 'shortfall';
    case Residents = 'residents';
    case None = 'none';
}
