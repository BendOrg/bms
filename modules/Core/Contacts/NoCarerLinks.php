<?php

namespace Modules\Core\Contacts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\Contact;

/** The answer when no module keeps carer links: nobody looks after anybody. */
final class NoCarerLinks implements CarerLinks
{
    public function carersOf(Contact $person, ?CarbonImmutable $on = null): Collection
    {
        return new Collection;
    }

    public function caredForBy(Contact $carer, ?CarbonImmutable $on = null): Collection
    {
        return new Collection;
    }

    public function looksAfter(Contact $carer, Contact $person, ?CarbonImmutable $on = null): bool
    {
        return false;
    }
}
