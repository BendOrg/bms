<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyRegistry;
use Tests\Support\SweepFixtures;

const SWEEP_OWN_REQUEST = [
    'POST me/removal',
    // Setting up one's own two-step log-in, or making new recovery codes, is a change a read-only log-in may make, about itself only.
    'POST me/two-step',
    'POST me/two-step/codes',
];

/** Own-request routes that need a right code from the person's phone: the sweep has none, so they must answer without error and write nothing. */
const SWEEP_OWN_NEEDS_CODE = ['POST me/two-step', 'POST me/two-step/codes'];

/** Routes either may use, with the reason. They are still walked, and must change nothing. */
const SWEEP_ALLOWED = [
    // Everyone signs out.
    'POST logout' => 'signing out is not a change to BMS data',
    // Guest routes: without a right password or a valid token they change nothing.
    'POST login' => 'the log-in form; it changes nothing without a right password',
    'POST login/two-step' => 'the second log-in step; it changes nothing without a pending log-in and a right code',
    'POST password/set' => 'the one-time password link; it changes nothing without a valid token',
    'POST login-email/{token}' => 'the link of a system admin\'s request to move a log-in email; it changes nothing without a valid token and the person\'s password',
    'POST password/forgot' => 'guest only; a logged-in person is sent away and nothing changes',
    'POST csp-report' => 'browsers post content security policy reports here, which are only logged (#234)',
];

/** Fills each route parameter with a real record, so the walk reaches the controller's own checks, not a 404. */
/**
 * Each module's SweepRecords (modules/<Name>/tests/Feature/SweepRecords.php), in the order of
 * bootstrap/providers.php, so a module can reuse the records of a module it builds on.
 *
 * @return list<SweepFixtures>
 */
function sweepFixtures(): array
{
    $fixtures = [];
    foreach (require base_path('bootstrap/providers.php') as $provider) {
        if (! str_starts_with($provider, 'Modules\\')) {
            continue;
        }
        $class = substr($provider, 0, strrpos($provider, '\\')).'\\tests\\Feature\\SweepRecords';
        if (class_exists($class)) {
            $fixture = new $class;
            expect($fixture)->toBeInstanceOf(SweepFixtures::class);
            $fixtures[] = $fixture;
        }
    }

    return $fixtures;
}

/** @return array{0: array<string, int|string|null>, 1: array<string, int|string>} the route parameters and the form fields */
function sweepRecords(Contact $actor): array
{
    $fixtures = sweepFixtures();
    $params = [];
    foreach ($fixtures as $fixture) {
        $mine = $fixture->parameters($actor, $params);
        expect(array_keys(array_intersect_key($mine, $params)))->toBe([], $fixture::class.' names a parameter an earlier module already gives');
        $params += $mine;
    }
    $fields = [];
    foreach ($fixtures as $fixture) {
        $fields += $fixture->fields($params);
    }

    return [$params, $fields];
}

it('refuses every change to an Auditors member and to a log-in in no access group', function (string $who) {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    Mail::fake();
    $actor = $who === 'auditors' ? Contact::factory()->inGroup('auditors')->create() : Contact::factory()->inNoGroup()->create();
    // The fields pass the usual validation, so a route that validates before it checks the ability
    // still reaches the check instead of stopping at a harmless error.
    [$params, $body] = sweepRecords($actor);
    $moduleKey = array_key_last(app(ModuleRegistry::class)->all());
    $policyKey = array_key_last(app(PolicyRegistry::class)->all());

    $walked = 0;
    $problems = [];
    foreach (Route::getRoutes() as $route) {
        $methods = array_diff($route->methods(), ['GET', 'HEAD']);
        if ($methods === []) {
            continue;
        }
        $method = reset($methods);
        $uri = $route->uri();
        $values = $params;
        $values['key'] = str_starts_with($uri, 'modules/') ? $moduleKey : $policyKey;
        $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($values, $uri) {
            expect(array_key_exists($m[1], $values))->toBeTrue("No record for {{$m[1]}} in {$uri}: add one to the SweepRecords of its module.");

            return (string) $values[$m[1]];
        }, $uri);

        $this->actingAs($actor);
        $before = AuditEntry::query()->where('action', '!=', 'logout')->count();
        $response = $this->call($method, $path, $body);
        $changed = AuditEntry::query()->where('action', '!=', 'logout')->count() !== $before;
        $walked++;

        // Every route not listed above refuses outright. A harmless validation error is not enough: it would
        // hide a route that checks nothing once the form is right.
        $label = "{$method} {$uri}";
        $status = $response->status();
        if (in_array($label, SWEEP_OWN_REQUEST, true)) {
            // Allowed to change, but only the actor's own request.
            $expected = in_array($label, SWEEP_OWN_NEEDS_CODE, true) ? 0 : 1;
            if ($response->status() >= 400 || AuditEntry::query()->where('action', '!=', 'logout')->count() - $before !== $expected) {
                $problems[] = "{$label} did not record exactly the actor's own request (or, without a code, nothing)";
            }
        } elseif ($changed) {
            $problems[] = "{$label} answered {$status} and wrote an audit entry";
        } elseif ($status !== 403 && ! array_key_exists($label, SWEEP_ALLOWED)) {
            $problems[] = "{$label} answered {$status}, not 403";
        }
    }

    expect($problems)->toBe([])
        ->and($walked)->toBeGreaterThan(70);
})->with(['auditors', 'no access group']);

it('opens every page for a system admin while a module is switched off, none with an error (#452)', function (string $off) {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    Mail::fake();
    $actor = Contact::factory()->systemAdmin()->create(['details_confirmed_at' => now()]);
    [$params] = sweepRecords($actor);
    app(ModuleRegistry::class)->switchTo($off, false, 'Made-up: switched off for a test');

    $opened = [];
    $problems = [];
    foreach (Route::getRoutes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }
        $uri = $route->uri();
        // A page without a record of its own in the sweep (a token, a file's path) cannot be opened here.
        preg_match_all('/\{(\w+)\??\}/', $uri, $names);
        $values = $params + ['key' => str_starts_with($uri, 'modules/') ? $off : array_key_last(app(PolicyRegistry::class)->all())];
        if (array_diff($names[1], array_keys($values)) !== []) {
            continue;
        }
        $path = '/'.ltrim((string) preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $values[$m[1]], $uri), '/');
        $response = $this->actingAs($actor)->get($path);
        $opened[$uri] = $response->getStatusCode();
        if ($response->getStatusCode() >= 500) {
            $problems[] = "{$path}: ".($response->exception?->getMessage() ?? $response->getStatusCode());
        }
    }

    expect($problems)->toBe([])
        ->and($opened['register'] ?? null)->toBe(200)
        ->and($opened['work-hours'] ?? null)->toBe(404);
})->with(['workhours']);
