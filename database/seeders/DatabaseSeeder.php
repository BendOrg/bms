<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Seeders\CoreSeeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * The seven starter access groups with one made-up log-in in each, and a made-up accepted version of
     * each settings policy, so the register and work hours can be built up by
     * hand. DemoSeeder adds the made-up register, the Electricity Agreement
     * and work hours on request.
     */
    public function run(): void
    {
        // Seeded data is made up. Production holds the real roll.
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $this->call(CoreSeeder::class);
    }
}
