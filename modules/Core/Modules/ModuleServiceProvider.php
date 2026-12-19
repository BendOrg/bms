<?php

namespace Modules\Core\Modules;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Import\OldBmsImporter;
use Modules\Core\Import\OldBmsImporters;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Privacy\PersonalData;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;
use ReflectionClass;

/**
 * The base of every module's service provider, Core's included (#137). A module names its key in KEY and
 * answers the methods below; this class adds the answers to Core's registries in a fixed order, then loads
 * the module's config, migrations, views, Blade components and routes from the folders CLAUDE.md lists.
 *
 * Order in boot(): the module's definition, its policies, its abilities, its settings and their made-up values,
 * its personal data, its demo seeder, then bootModule() for the rest (menu, page slots, events, middleware),
 * then its nightly jobs, its commands and its files. A module's provider sits in bootstrap/providers.php after
 * the providers of the modules it uses, so the policies and modules its declarations name are known by then.
 *
 * Routes: routes/web.php sits behind the `web` middleware and, for a switchable module, `module:<KEY>`, so its
 * pages answer 404 while it is off. routes/open.php, if there is one, holds the few routes that must answer
 * while the module is off (another module's page asks them), behind `web` only.
 *
 * Blade components: `resources/views/components/<name>.blade.php` is `<x-<KEY>::<name>>` (#145).
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /** The module's key: its folder name in lower case (CLAUDE.md, "Persistent names"). */
    public const KEY = '';

    /** What the module is, for the Modules page and the module switch. Its key is KEY. */
    abstract protected function definition(): ModuleDefinition;

    /** Its abilities (AbilityRegistry::add, each naming KEY) and their starter ticks; also the Gates on records. */
    protected function abilities(AbilityRegistry $abilities): void {}

    /** @return list<PolicyDefinition> the settings policies it declares */
    protected function policies(): array
    {
        return [];
    }

    /** @return list<SettingDefinition> its policy settings, each in a policy declared by now */
    protected function settings(): array
    {
        return [];
    }

    /** @return array<string, string> the made-up value of each of its settings for test sites (PolicySeeding) */
    protected function demoValues(): array
    {
        return [];
    }

    /** What it holds about a person, for data removal; null when it holds nothing. */
    protected function personalData(): ?PersonalData
    {
        return null;
    }

    /** @return list<class-string> its artisan commands */
    protected function consoleCommands(): array
    {
        return [];
    }

    /** Its nightly jobs: NightlyJobs::add($schedule, static::KEY, ...), so they stop while it is off. */
    protected function schedule(Schedule $schedule): void {}

    /** @return class-string|null the seeder of its made-up demo data, run by DemoSeeder in the providers' order */
    protected function demoSeeder(): ?string
    {
        return null;
    }

    /** @return class-string<OldBmsImporter>|null its part of the import of the old BMS, run by bms:import in the providers' order */
    protected function oldBmsImporter(): ?string
    {
        return null;
    }

    /** Container bindings of the module, after its config is merged. */
    protected function registerModule(): void {}

    /** Everything else it adds: menu, page slots, leaving-user pages, stop pages, listeners, middleware. */
    protected function bootModule(): void {}

    final public function register(): void
    {
        $config = $this->modulePath('config/'.static::KEY.'.php');
        if (is_file($config)) {
            // The module's technical limits, read as config('<key>.<name>') (#148).
            $this->mergeConfigFrom($config, static::KEY);
        }
        $this->registerModule();
    }

    final public function boot(): void
    {
        $definition = $this->definition();
        if (static::KEY === '' || $definition->key !== static::KEY) {
            throw new LogicException(static::class.' defines the module \''.$definition->key.'\' but its KEY is \''.static::KEY.'\'.');
        }
        $this->app->make(ModuleRegistry::class)->define($definition);
        $this->app->make(PolicyRegistry::class)->declare(...$this->policies());
        $this->abilities($this->app->make(AbilityRegistry::class));
        $settings = $this->app->make(SettingRegistry::class);
        $settings->define(...$this->settings());
        $settings->demoValues($this->demoValues());
        $personal = $this->personalData();
        if ($personal !== null) {
            $this->app->make(PersonalDataRegistry::class)->add($personal);
        }
        $seeder = $this->demoSeeder();
        if ($seeder !== null) {
            $this->app->make(DemoSeeders::class)->add($seeder);
        }
        $importer = $this->oldBmsImporter();
        if ($importer !== null) {
            $this->app->make(OldBmsImporters::class)->add($importer);
        }

        $this->bootModule();

        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $this->schedule($schedule));
        if ($this->app->runningInConsole()) {
            $this->commands($this->consoleCommands());
        }

        $this->loadMigrationsFrom($this->modulePath('database/migrations'));
        $this->loadViewsFrom($this->modulePath('resources/views'), static::KEY);
        if (is_dir($components = $this->modulePath('resources/views/components'))) {
            Blade::anonymousComponentPath($components, static::KEY);
        }

        if (! $this->app->routesAreCached()) {
            Route::middleware($definition->switchable ? ['web', 'module:'.static::KEY] : ['web'])->group($this->modulePath('routes/web.php'));
            if (is_file($open = $this->modulePath('routes/open.php'))) {
                Route::middleware('web')->group($open);
            }
        }
    }

    /** A path inside the module's folder, the one its provider sits in. */
    protected function modulePath(string $path): string
    {
        return dirname((string) (new ReflectionClass(static::class))->getFileName()).'/'.$path;
    }
}
