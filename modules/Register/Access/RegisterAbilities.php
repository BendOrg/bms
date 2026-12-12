<?php

namespace Modules\Register\Access;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Register\WhoLivesWhere;

class RegisterAbilities
{
    public static function register(): void
    {
        // Treasurer and secretary are equal over the register.
        Gate::define('view-register', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Convenor, AccessLevel::Auditor));

        Gate::define('edit-register', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        // Until residents sign for themselves (#73), whoever edits the register records paper signatures.
        Gate::define('record-signatures', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('view-contacts', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('final-accounts', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        Gate::define('view-birthdates', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        // Whoever sees the roll, the person themselves, or the person they look after.
        Gate::define('see-person', function (Contact $user, Contact $person) {
            if (Gate::forUser($user)->allows('view-register')) {
                return true;
            }
            if ($person->id === $user->id) {
                return true;
            }

            // Only a current link grants anything; a withdrawn contact, on either side, grants nothing.
            return $user->isCarerOf($person);
        });

        // Whoever sees the roll, or a lot the user lives on, sits for or owns.
        Gate::define('see-lot', fn (Contact $user, Lot $lot) => Gate::forUser($user)->allows('view-register')
            || in_array($lot->id, (new WhoLivesWhere)->visibleLotIds($user), true));
    }

    private static function is(Contact $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
