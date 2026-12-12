<?php

namespace Modules\Core\Access;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;

class Abilities
{
    public static function register(): void
    {
        // Treasurer and secretary have equal rights over people and access.
        Gate::define('manage-logins', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('change-level', fn (Contact $actor, Contact $target) => self::is($actor, AccessLevel::Treasurer, AccessLevel::Secretary)
            && $actor->id !== $target->id);

        Gate::define('manage-settings', fn (Contact $user) => self::is($user, AccessLevel::Treasurer));

        Gate::define('view-audit', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        Gate::define('view-settings', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        // Temporary mapping until the roles design: it lives here and nowhere else, so the roles design can replace it.
        Gate::define('see-policies', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor, AccessLevel::Secretary));

        Gate::define('draft-policies', fn (Contact $user) => self::is($user, AccessLevel::Treasurer));

        Gate::define('review-policies', fn (Contact $user) => self::is($user, AccessLevel::Secretary, AccessLevel::Treasurer));
    }

    private static function is(Contact $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
