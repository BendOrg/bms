<?php

namespace Modules\Core\Modules;

use Illuminate\Database\Seeder;

/**
 * The seeders of each module's made-up demo data, which DemoSeeder runs in the order the modules added them
 * (their providers' order, so a module's seeder runs after those of the modules it stands on).
 */
class DemoSeeders
{
    /** @var list<class-string<Seeder>> */
    private array $seeders = [];

    /** @param  class-string<Seeder>  $seeder */
    public function add(string $seeder): void
    {
        $this->seeders[] = $seeder;
    }

    /** @return list<class-string<Seeder>> */
    public function all(): array
    {
        return $this->seeders;
    }
}
