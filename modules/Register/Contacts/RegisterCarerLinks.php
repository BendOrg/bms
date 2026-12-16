<?php

namespace Modules\Register\Contacts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Contacts\CarerLinks;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;

/** Core's question "who looks after whom?", answered from the register's carer links (CarerLink::inForce). */
final class RegisterCarerLinks implements CarerLinks
{
    public function carersOf(Contact $person, ?CarbonImmutable $on = null): Collection
    {
        return Contact::current()
            ->whereIn('id', CarerLink::query()->inForce($on)->where('contact_id', $person->id)->select('carer_contact_id'))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get();
    }

    public function caredForBy(Contact $carer, ?CarbonImmutable $on = null): Collection
    {
        return Contact::current()
            ->whereIn('id', CarerLink::query()->inForce($on)->where('carer_contact_id', $carer->id)->select('contact_id'))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get();
    }

    public function looksAfter(Contact $carer, Contact $person, ?CarbonImmutable $on = null): bool
    {
        return $carer->withdrawn_at === null && $person->withdrawn_at === null && $carer->id !== $person->id
            && CarerLink::query()->inForce($on)->where('carer_contact_id', $carer->id)->where('contact_id', $person->id)->exists();
    }
}
