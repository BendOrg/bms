<?php

namespace Modules\Core\Logins;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;

/**
 * What "a working log-in" means, in one place (#163): a contact that is not withdrawn, has a log-in of
 * any kind (a leaving user included) and is switched on. Logging in, the two-step code, the forgot link
 * and setting a password all use it, so none of them can leave a condition out.
 */
final class WorkingLogin
{
    /** One message for every failed log-in, so the page never tells which emails BMS knows (#78). */
    public const FAILED = 'The email or password is wrong, or this log-in is switched off.';

    /**
     * @param  Builder<Contact>  $query
     * @return Builder<Contact>
     */
    public static function constrain(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('withdrawn_at'))
            ->where($query->qualifyColumn('login'), '!=', LoginKind::None->value)
            ->where($query->qualifyColumn('active'), true);
    }

    /** @return Builder<Contact> */
    public static function query(): Builder
    {
        return self::constrain(Contact::query());
    }

    /**
     * The same, as credentials for the user provider and the password broker; add the email or id to it.
     *
     * @return array<int|string, mixed>
     */
    public static function credentials(): array
    {
        return [fn (Builder $query) => self::constrain($query)];
    }
}
