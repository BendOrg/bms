<?php

namespace Modules\Core\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use RuntimeException;

/**
 * Made-up log-ins, one for each access level except Former resident (eight), and an accepted, made-up
 * version of each settings policy (BMS Application and Work Contributions, in effect from 2016-07-01).
 * Nobody starts as a former resident: the register's demo data adds one.
 * Every address ends in @example.test. All share the password in SEED_PASSWORD.
 */
class CoreSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $password = self::seedPassword();

        foreach (AccessLevel::invitable() as $level) {
            self::makeUser('Made-up', $level->label(), str_replace('_', '-', $level->value).'@example.test', $level, $password);
        }

        foreach (array_keys(PolicySeeding::VALUES) as $policyKey) {
            PolicySeeding::seed($policyKey);
        }
    }

    /** The shared made-up password, checked before any log-in is made. */
    public static function seedPassword(): string
    {
        $password = (string) config('bms.seed_password');
        $min = (int) config('bms.password_min_length');

        if ($password === '') {
            throw new RuntimeException('Refusing to seed log-ins: SEED_PASSWORD is empty. Set it in .env (staging: the server .env).');
        }
        if (mb_strlen($password) < $min) {
            throw new RuntimeException("Refusing to seed log-ins: SEED_PASSWORD must be at least {$min} characters.");
        }

        return $password;
    }

    public static function makeUser(string $firstName, string $lastName, string $email, AccessLevel $level, string $password): Contact
    {
        $user = new Contact(['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'password' => $password]);
        $user->forceFill([
            'access_level' => $level->value,
            'active' => true,
            'password_set_at' => now(),
            'details_confirmed_at' => now(),
        ])->save();

        return $user;
    }
}
