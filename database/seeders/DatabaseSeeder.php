<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Register\Seeders\RegisterSeeder;
use Modules\WorkHours\Seeders\WorkHoursSeeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Seeded data is made up. Production holds the real roll.
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $this->call(CoreSeeder::class);
        $this->call(RegisterSeeder::class);
        $this->call(WorkHoursSeeder::class);
    }
}
