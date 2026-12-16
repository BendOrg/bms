<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Writes the skeleton of a new module (#144): the folders CLAUDE.md lists, a service provider that defines the
 * module with its code, its routes file and a demo seeder that refuses production. It changes no existing
 * file; it prints the lines to add elsewhere. docs/adding-a-module.md says what comes next.
 */
class MakeModule extends Command
{
    protected $signature = 'bms:make-module
        {name : The module\'s name in StudlyCase, such as Electricity}
        {code : Its short code, the prefix of its persistent names, such as el}
        {--path= : The folder to write it in (default: modules/)}';

    protected $description = 'Write the skeleton of a new module (changes no existing file)';

    /** The folders every module has (CLAUDE.md, "Code layout"); each empty one gets a .gitkeep. */
    public const FOLDERS = [
        'Models', 'Http/Controllers', 'Http/Middleware', 'Console', 'Mail', 'Policies', 'Settings', 'Seeders',
        'database/migrations', 'database/factories', 'resources/views', 'routes', 'tests/Unit', 'tests/Feature', 'config',
    ];

    public function handle(Filesystem $files, ModuleRegistry $modules): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('A module is made in a development checkout, never on the server.');

            return self::FAILURE;
        }

        $name = (string) $this->argument('name');
        $code = (string) $this->argument('code');
        $key = strtolower($name);

        if (preg_match('/^[A-Z][A-Za-z]+$/', $name) !== 1) {
            $this->error('The name is StudlyCase letters, such as Electricity or WorkHours.');

            return self::FAILURE;
        }
        if (preg_match('/^[a-z]{2,10}$/', $code) !== 1) {
            $this->error('The code is 2 to 10 lowercase letters, such as el.');

            return self::FAILURE;
        }
        $taken = ['bms', 'core', 'register'];
        foreach ($modules->all() as $definition) {
            $taken = [...$taken, $definition->key, $definition->code()];
        }
        if (in_array($key, $taken, true) || in_array($code, $taken, true)) {
            $this->error("The key '{$key}' or the code '{$code}' is taken already.");

            return self::FAILURE;
        }

        $base = rtrim((string) ($this->option('path') ?: base_path('modules')), '/');
        $dir = "{$base}/{$name}";
        if ($files->exists($dir)) {
            $this->error("{$dir} exists already.");

            return self::FAILURE;
        }

        foreach (self::FOLDERS as $folder) {
            $files->ensureDirectoryExists("{$dir}/{$folder}");
        }
        $files->put("{$dir}/{$name}ServiceProvider.php", $this->provider($name, $key, $code));
        $files->put("{$dir}/routes/web.php", $this->routes($name, $key, $code));
        $files->put("{$dir}/config/{$key}.php", $this->config($name, $key));
        $files->put("{$dir}/Seeders/{$name}Seeder.php", $this->seeder($name));
        foreach (self::FOLDERS as $folder) {
            if ($files->files("{$dir}/{$folder}") === [] && $files->directories("{$dir}/{$folder}") === []) {
                $files->put("{$dir}/{$folder}/.gitkeep", '');
            }
        }

        $this->info("Wrote the {$name} module in {$dir}.");
        $this->line('Now, by hand (docs/adding-a-module.md has the whole list):');
        $this->line("  1. bootstrap/providers.php: add Modules\\{$name}\\{$name}ServiceProvider::class after the providers of the modules it uses.");
        $this->line("  2. tests/Unit/Architecture/ModulesTest.php: add '{$name}' => [the modules it may use] to MODULE_LAYERS.");
        $this->line("  3. phpstan.neon: add modules/{$name}/database/migrations to databaseMigrationsPath.");
        $this->line('  4. sail composer dump-autoload, once it has a factory.');

        return self::SUCCESS;
    }

    private function provider(string $name, string $key, string $code): string
    {
        $label = Str::ucfirst(Str::lower(Str::headline($name)));

        return <<<PHP
<?php

namespace Modules\\{$name};

use Illuminate\\Support\\Facades\\Route;
use Illuminate\\Support\\ServiceProvider;
use Modules\\Core\\Modules\\DemoSeeders;
use Modules\\Core\\Modules\\ModuleDefinition;
use Modules\\Core\\Modules\\ModuleRegistry;
use Modules\\{$name}\\Seeders\\{$name}Seeder;

/**
 * Everything the {$label} module adds to BMS. docs/adding-a-module.md lists the registries it may fill
 * here: abilities and their starter ticks, its policy and settings with their demo values, personal data,
 * menu items, page slots, leaving-user pages, stop pages and nightly jobs.
 */
class {$name}ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The module's technical settings, read as config('{$key}.<key>') (#148).
        \$this->mergeConfigFrom(__DIR__.'/config/{$key}.php', '{$key}');
    }

    public function boot(): void
    {
        \$this->app->make(ModuleRegistry::class)->define(new ModuleDefinition(
            key: '{$key}',
            name: '{$label}',
            description: 'What the module is for, in one line',
            owns: [],
            code: '{$code}',
        ));

        \$this->app->make(DemoSeeders::class)->add({$name}Seeder::class);

        \$this->loadMigrationsFrom(__DIR__.'/database/migrations');
        \$this->loadViewsFrom(__DIR__.'/resources/views', '{$key}');

        if (! \$this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }
}

PHP;
    }

    private function routes(string $name, string $key, string $code): string
    {
        $path = Str::kebab($name);

        return <<<PHP
<?php

use Illuminate\\Support\\Facades\\Route;

// The {$key} module's pages, all under /{$path}/ (CLAUDE.md, "Persistent names"). They close while it is switched off.
Route::middleware(['auth', 'module:{$key}'])->group(function () {
    // Route::get('/{$path}', ...)->name('{$code}.index');   // every route is named "<code>.<name>" (#223)
});

PHP;
    }

    private function config(string $name, string $key): string
    {
        return <<<PHP
<?php

// The {$name} module's technical limits, read as config('{$key}.<key>'). Business rules (hours, rates,
// limits) are dated policy settings, never here. env() is allowed in this file: it is cached with the rest.
return [
];

PHP;
    }

    private function seeder(string $name): string
    {
        return <<<PHP
<?php

namespace Modules\\{$name}\\Seeders;

use Illuminate\\Database\\Seeder;
use Modules\\Core\\Seeders\\SeedGuard;

/** The {$name} module's made-up demo data, run by DemoSeeder after the modules it stands on. */
class {$name}Seeder extends Seeder
{
    public function run(): void
    {
        SeedGuard::refuseProduction();
    }
}

PHP;
    }
}
