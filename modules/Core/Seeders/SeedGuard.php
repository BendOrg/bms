<?php

namespace Modules\Core\Seeders;

use RuntimeException;

/** Seeded data is made up, and production holds the real roll: every seeder starts with refuseProduction(). */
final class SeedGuard
{
    public static function refuseProduction(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed: APP_ENV is production. Seeders generate made-up data and never run there.');
        }
    }
}
