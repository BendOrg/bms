<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Register\Seeders\RegisterSeeder;
use Modules\WorkHours\Seeders\WorkHoursSeeder;
use RuntimeException;

/**
 * The made-up register and work hours, on request:
 * `sail artisan db:seed --class=DemoSeeder` after the default seed.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }

        $this->call(RegisterSeeder::class);
        $this->call(WorkHoursSeeder::class);
    }
}
