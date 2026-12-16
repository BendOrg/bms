<?php

namespace Modules\Core\Contacts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\Contact;

/**
 * Who looks after whom. Core asks; the module that keeps carer links answers (Register binds its
 * implementation in its service provider), so Core uses nothing of that module. Without one bound,
 * nobody looks after anybody (NoCarerLinks).
 *
 * A day of null means today. Only a link in force on the day counts, and only between contacts that are
 * not withdrawn.
 */
interface CarerLinks
{
    /** @return Collection<int, Contact> the current carers of the person, by first name, last name and id */
    public function carersOf(Contact $person, ?CarbonImmutable $on = null): Collection;

    /** @return Collection<int, Contact> the current people the carer looks after, by first name, last name and id */
    public function caredForBy(Contact $carer, ?CarbonImmutable $on = null): Collection;

    /** Whether the carer looks after the person on the day. */
    public function looksAfter(Contact $carer, Contact $person, ?CarbonImmutable $on = null): bool;
}
