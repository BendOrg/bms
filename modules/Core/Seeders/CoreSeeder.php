<?php

namespace Modules\Core\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Core\Access\AccessLevel;
use RuntimeException;

/**
 * Made-up log-ins: one per access level, plus 20 neighbours.
 * Every address ends in @example.test. All share the password in SEED_PASSWORD.
 */
class CoreSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $password = (string) config('bms.seed_password');
        $min = (int) config('bms.password_min_length');

        if ($password === '') {
            throw new RuntimeException('Refusing to seed log-ins: SEED_PASSWORD is empty. Set it in .env (staging: the server .env).');
        }
        if (mb_strlen($password) < $min) {
            throw new RuntimeException("Refusing to seed log-ins: SEED_PASSWORD must be at least {$min} characters.");
        }

        foreach (AccessLevel::cases() as $level) {
            $this->makeUser('Made-up '.$level->label(), str_replace('_', '-', $level->value).'@example.test', $level, $password);
        }

        for ($i = 0; $i < 20; $i++) {
            $this->makeUser(fake()->name(), fake()->unique()->userName().'@example.test', AccessLevel::Neighbour, $password);
        }
    }

    private function makeUser(string $name, string $email, AccessLevel $level, string $password): void
    {
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->forceFill([
            'access_level' => $level->value,
            'active' => true,
            'password_set_at' => now(),
        ])->save();
    }
}
