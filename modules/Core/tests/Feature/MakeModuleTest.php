<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Blade;
use Modules\Core\Console\MakeModule;
use Modules\Core\Modules\DemoSeeders;
use Modules\Core\Modules\ModuleRegistry;

/*
 * bms:make-module writes a new module's skeleton (#144). The tests write it in a folder of their own under
 * the system's temporary folder, never in modules/, and remove it afterwards.
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/bms-make-module-'.bin2hex(random_bytes(6));
    mkdir($this->dir);
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->dir);
});

it('writes the folders, a provider, the routes and a seeder that refuses production', function () {
    $this->artisan('bms:make-module', ['name' => 'StreetLights', 'code' => 'sl', '--path' => $this->dir])
        ->expectsOutputToContain('Modules\StreetLights\StreetLightsServiceProvider::class')
        ->assertSuccessful();

    $module = "{$this->dir}/StreetLights";
    foreach (MakeModule::FOLDERS as $folder) {
        expect(is_dir("{$module}/{$folder}"))->toBeTrue("{$folder} is missing");
    }
    expect(file_exists("{$module}/Models/.gitkeep"))->toBeTrue()
        ->and(file_exists("{$module}/routes/.gitkeep"))->toBeFalse();

    $provider = (string) file_get_contents("{$module}/StreetLightsServiceProvider.php");
    expect($provider)->toContain('namespace Modules\StreetLights;')
        ->toContain('extends ModuleServiceProvider')
        ->toContain("public const KEY = 'streetlights'")
        ->toContain("code: 'sl'")
        ->toContain("name: 'Street lights'");
    expect((string) file_get_contents("{$module}/routes/web.php"))->toContain('/street-lights/');
    expect((string) file_get_contents("{$module}/Seeders/StreetLightsSeeder.php"))->toContain('SeedGuard::refuseProduction()');

    foreach (["{$module}/StreetLightsServiceProvider.php", "{$module}/routes/web.php", "{$module}/Seeders/StreetLightsSeeder.php", "{$module}/config/streetlights.php"] as $file) {
        exec('php -l '.escapeshellarg($file).' 2>&1', $out, $status);
        expect($status)->toBe(0, implode("\n", $out));
    }
    // The skeleton passes the project's code style as written, so CI's pint check passes on its first commit.
    exec('php '.escapeshellarg(base_path('vendor/bin/pint')).' --test '.escapeshellarg($module).' 2>&1', $out, $status);
    expect($status)->toBe(0, implode("\n", $out));
});

it('writes a provider that defines the module with its code and its demo seeder', function () {
    $this->artisan('bms:make-module', ['name' => 'Orchard', 'code' => 'orc', '--path' => $this->dir])->assertSuccessful();

    require_once "{$this->dir}/Orchard/Seeders/OrchardSeeder.php";
    require_once "{$this->dir}/Orchard/OrchardServiceProvider.php";
    $this->app->register('Modules\Orchard\OrchardServiceProvider');

    $definition = app(ModuleRegistry::class)->all()['orchard'];
    expect($definition->code())->toBe('orc')
        ->and(app(DemoSeeders::class)->all())->toContain('Modules\Orchard\Seeders\OrchardSeeder')
        // Its own config file is merged under its key (#148).
        ->and(config('orchard'))->toBe([]);
});

it('gives the module a Blade component namespace under its key (#145)', function () {
    $this->artisan('bms:make-module', ['name' => 'Grove', 'code' => 'grv', '--path' => $this->dir])->assertSuccessful();
    mkdir("{$this->dir}/Grove/resources/views/components", recursive: true);
    file_put_contents("{$this->dir}/Grove/resources/views/components/tree.blade.php", "@props(['kind'])\n<p>A {{ \$kind }} tree</p>\n");

    require_once "{$this->dir}/Grove/Seeders/GroveSeeder.php";
    require_once "{$this->dir}/Grove/GroveServiceProvider.php";
    $this->app->register('Modules\Grove\GroveServiceProvider');

    expect(Blade::render('<x-grove::tree kind="pear" />'))->toContain('A pear tree');
});

it('refuses a bad name, a bad code, a code or key in use, and a module that exists', function (array $arguments) {
    if (($arguments['name'] ?? '') === 'Existing') {
        mkdir("{$this->dir}/Existing");
    }
    $this->artisan('bms:make-module', [...$arguments, '--path' => $this->dir])->assertFailed();

    expect(glob("{$this->dir}/*/*"))->toBe([]);
})->with([
    'lowercase name' => [['name' => 'electricity', 'code' => 'el']],
    'name with a digit' => [['name' => 'Power2', 'code' => 'el']],
    'one-letter code' => [['name' => 'Electricity', 'code' => 'e']],
    'code with a capital' => [['name' => 'Electricity', 'code' => 'El']],
    'work hours\' code' => [['name' => 'Electricity', 'code' => 'wh']],
    'a reserved code' => [['name' => 'Electricity', 'code' => 'bms']],
    'work hours\' key' => [['name' => 'Workhours', 'code' => 'wk']],
    'a folder that exists' => [['name' => 'Existing', 'code' => 'ex']],
]);

it('writes nothing on a production server', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('bms:make-module', ['name' => 'Electricity', 'code' => 'el', '--path' => $this->dir])->assertFailed();

    expect(glob("{$this->dir}/*"))->toBe([]);
});
