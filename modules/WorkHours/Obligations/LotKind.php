<?php

namespace Modules\WorkHours\Obligations;

/** What a lot is in a period's overview: lived in, owned by an organisation, or without residents all period. */
enum LotKind: string
{
    case Residents = 'residents';
    case Organisation = 'organisation';
    case Vacant = 'vacant';
}
