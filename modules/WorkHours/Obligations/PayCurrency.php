<?php

namespace Modules\WorkHours\Obligations;

/** The currency a lot owner chose to pay the work-hour bill in (currency_choices.currency). */
enum PayCurrency: string
{
    case Dollars = 'dollars';
    case Alternative = 'alternative';
}
