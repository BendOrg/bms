<?php

namespace Modules\WorkHours\Entries;

use Illuminate\Support\Collection;
use Modules\Core\Logins\WorkingLogin;
use Modules\Core\Models\Contact;

/**
 * Who can answer in BMS for the hours of a person (#452): the person, when they can log in, otherwise each current
 * carer who can. Nobody is left for someone without either, so an officer settles their entries.
 */
final class EntryAnswerers
{
    /** @return Collection<int, Contact> */
    public static function of(Contact $worker): Collection
    {
        if (WorkingLogin::query()->whereKey($worker->id)->exists()) {
            return collect([$worker]);
        }

        // A leaving user sees only their own hours, so they cannot answer for someone else.
        return WorkingLogin::query()->whereKey($worker->carers()->modelKeys())->orderBy('id')->get()
            ->reject(fn (Contact $carer): bool => $carer->isLeavingUser())->values()->toBase();
    }

    public static function includes(Contact $worker, Contact $viewer): bool
    {
        return self::of($worker)->contains(fn (Contact $person): bool => $person->id === $viewer->id);
    }
}
