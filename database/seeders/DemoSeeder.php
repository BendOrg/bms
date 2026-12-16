<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Seeders\SeedGuard;

/**
 * The made-up demo data of every module (the register, work hours, ...), on request:
 * `sail artisan db:seed --class=DemoSeeder` after the default seed. Each module adds its seeder in its
 * service provider (DemoSeeders).
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        SeedGuard::refuseProduction();

        foreach (app(DemoSeeders::class)->all() as $seeder) {
            $this->call($seeder);
        }
    }
}
