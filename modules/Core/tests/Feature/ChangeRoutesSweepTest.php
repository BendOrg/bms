<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\RemovalRequest;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\HouseholdAgent;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Models\PolicySignature;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\Project;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

/*
 * The safety net CLAUDE.md rule 8 asks for: walk every route that changes something (anything but GET and
 * HEAD) as an Auditors member and as a log-in in no access group, and check that each one is refused, or
 * that it changes nothing (no audit entry, since every change writes one). PATCH /me and POST /me/confirm
 * are refused too: changing one's own details needs edit-my-details, which neither holds. A route added
 * later is walked too, so it cannot be forgotten.
 */

/** Anyone may ask for their own data to be removed (#76): the one change a read-only log-in may make, and only about themself. */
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
    'POST password/forgot' => 'guest only; a logged-in person is sent away and nothing changes',
];

/** Fills each route parameter with a real record, so the walk reaches the controller's own checks, not a 404. */
function sweepParameters(Contact $actor): array
{
    $owner = LotOwner::factory()->create();
    $household = Household::factory()->create(['lot_id' => $owner->lot_id]);
    // The actor's own stay: a read-only log-in must not end even that.
    $occupancy = Occupancy::factory()->create(['contact_id' => $actor->id, 'household_id' => $household->id, 'role' => 'visitor']);
    $other = Occupancy::factory()->create(['household_id' => $household->id]);
    $final = new FinalAccount;
    $final->forceFill(['occupancy_id' => $other->id, 'raised_on' => '2027-01-01'])->save();
    $block = new IpBlock;
    $block->forceFill(['ip_address' => '203.0.113.9', 'failures' => 10, 'blocked_until' => now()->addHour()])->save();
    $signature = PolicySignature::factory()->create(['household_id' => $household->id]);
    $removalPerson = Contact::factory()->create();
    $removal = new RemovalRequest;
    $removal->forceFill(['contact_id' => $removalPerson->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => $removalPerson->id, 'status' => 'asked'])->save();
    $project = Project::factory()->create();
    $task = Task::factory()->create(['project_id' => $project->id, 'approved_by' => null, 'approved_at' => null]);
    // The actor's own board job and entry: object rules that say "the poster" or "the worker" still need the ability.
    $job = BoardJob::factory()->create(['posted_by' => $actor->id]);
    $entry = Entry::factory()->create(['worker_contact_id' => $actor->id, 'credit_contact_id' => $actor->id, 'entered_by' => $actor->id]);

    return [
        'group' => StarterGroups::ensure('residents')->key,
        'communityGroup' => Group::factory()->create()->id,
        'contact' => Contact::factory()->create()->id,
        'block' => $block->id,
        'removal' => $removal->id,
        'key' => null, // set per route: a policy key or a module key
        'number' => 1,
        'link' => CarerLink::factory()->create()->id,
        'change' => OwnerChange::record(Lot::query()->findOrFail($owner->lot_id), Contact::factory()->create(), 'moved_in')->id,
        'choice' => CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id])->id,
        'finalAccount' => $final->id,
        'household' => $household->id,
        'agent' => tap((new HouseholdAgent)->forceFill(['household_id' => $household->id, 'applies_from' => '2027-01-01']))->save()->id,
        'row' => ElectricityAgreement::factory()->create(['household_id' => $household->id])->id,
        'owner' => $owner->id,
        'lot' => $owner->lot_id,
        'occupancy' => $occupancy->id,
        'signature' => $signature->id,
        'job' => $job->id,
        'entry' => $entry->id,
        'exemption' => Exemption::factory()->create()->id,
        'sheet' => PaperSheet::factory()->create()->id,
        'project' => $project->id,
        'task' => $task->id,
        'path' => 'made-up.txt',
        'token' => str_repeat('a', 64),
        'start' => '2026-07-01',
        'bill' => tap((new PeriodBill)->forceFill(['period_start' => '2026-07-01', 'period_end' => '2026-12-31', 'hours' => 0, 'amount' => 0, 'billed_by' => $removalPerson->id]))->save()->id,
    ];
}

it('refuses every change to an Auditors member and to a log-in in no access group', function (string $who) {
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
    Mail::fake();
    $actor = $who === 'auditors' ? Contact::factory()->inGroup('auditors')->create() : Contact::factory()->inNoGroup()->create();
    $params = sweepParameters($actor);

    // A body that passes the usual validation, so a route that validates before it checks the ability
    // still reaches the check instead of stopping at a harmless error.
    $body = ['reason' => 'Made-up reason', 'login' => 'user', 'email' => 'x@example.test', 'name' => 'Made-up name',
        'group_id' => Project::query()->findOrFail($params['project'])->group_id, 'work_date' => '2027-01-15', 'hours' => '2'];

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
        $values['key'] = str_starts_with($uri, 'modules/') ? 'workhours' : 'work-contributions';
        $path = '/'.preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($values, $uri) {
            expect(array_key_exists($m[1], $values))->toBeTrue("No record for {{$m[1]}} in {$uri}: add one to sweepParameters().");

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
