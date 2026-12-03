<?php

namespace Modules\Core\Access;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

class Abilities
{
    public static function register(): void
    {
        // Treasurer and secretary have equal rights over people and access.
        Gate::define('manage-logins', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('change-level', fn (User $actor, User $target) => self::is($actor, AccessLevel::Treasurer, AccessLevel::Secretary)
            && $actor->id !== $target->id);

        Gate::define('manage-settings', fn (User $user) => self::is($user, AccessLevel::Treasurer));

        Gate::define('manage-holidays', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper));

        Gate::define('view-audit', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        Gate::define('view-settings', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));
    }

    private static function is(User $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
