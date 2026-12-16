<?php

namespace Modules\Core\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Modules\Core\Security\SecurityConfig;
use RuntimeException;

/**
 * The seven starter access groups, seven made-up log-ins, one in each group (the Finance Team's is also
 * a system admin), and an accepted, made-up version of each settings policy (BMS Application and Work
 * Contributions, in effect from 2016-07-01). Nobody starts as a leaving user: the register's demo data
 * adds one. Every address is the group's key at example.test. All share the password in SEED_PASSWORD.
 */
class CoreSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $password = self::seedPassword();

        StarterGroups::ensureAll();
        foreach (StarterGroups::all() as $group) {
            $kind = $group['key'] === 'finance-team' ? LoginKind::SystemAdmin : LoginKind::User;
            $user = self::makeUser('Made-up', $group['name'], "{$group['key']}@example.test", $kind, $password);
            StarterGroups::ensure($group['key'])->addMember($user, null);
        }

        foreach (array_keys(PolicySeeding::VALUES) as $policyKey) {
            PolicySeeding::seed($policyKey);
        }
    }

    /** The shared made-up password, checked before any log-in is made. */
    public static function seedPassword(): string
    {
        $password = (string) config('bms.seed_password');
        $min = SecurityConfig::int('password_min_length');

        if ($password === '') {
            throw new RuntimeException('Refusing to seed log-ins: SEED_PASSWORD is empty. Set it in .env (staging: the server .env).');
        }
        if (mb_strlen($password) < $min) {
            throw new RuntimeException("Refusing to seed log-ins: SEED_PASSWORD must be at least {$min} characters.");
        }

        return $password;
    }

    public static function makeUser(string $firstName, string $lastName, string $email, LoginKind $kind, string $password): Contact
    {
        $user = new Contact(['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'password' => $password]);
        $user->forceFill([
            'login' => $kind->value,
            'active' => true,
            'password_set_at' => now(),
            'details_confirmed_at' => now(),
        ])->save();

        return $user;
    }
}
