<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\SeedGuard;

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
        SeedGuard::refuseProduction();

        $this->call(CoreSeeder::class);
    }
}
