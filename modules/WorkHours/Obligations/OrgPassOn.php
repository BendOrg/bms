<?php

namespace Modules\WorkHours\Obligations;

/** The setting wh.org_passon: what is passed on for work on an organisation's lot. */
enum OrgPassOn: string
{
    case Worked = 'worked';
    case Received = 'received';
    case None = 'none';
}
