<?php

namespace Modules\Register\Access;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Register\Models\Person;

class RegisterAbilities
{
    public static function register(): void
    {
        // Treasurer and secretary are equal over the register.
        Gate::define('view-register', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Convenor, AccessLevel::Auditor));

        Gate::define('edit-register', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('view-contacts', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('final-accounts', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        Gate::define('view-birthdates', fn (User $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        // Whoever sees the roll, or the person themselves. Extended with household access in a later task.
        Gate::define('see-person', fn (User $user, Person $person) => Gate::forUser($user)->allows('view-register')
            || ($person->user_id !== null && $person->user_id === $user->id));
    }

    private static function is(User $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
