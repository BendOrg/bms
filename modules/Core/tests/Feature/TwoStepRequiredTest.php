<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\TwoStep\ResetTwoStep;
use PragmaRX\Google2FA\Google2FA;

beforeEach(fn () => $this->enforceTwoStep());

it('sends an officer without two-step log-in to set-up from any page', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($auditor)->get('/')->assertRedirect('/me/two-step');
    $this->actingAs($auditor)->get('/audit')->assertRedirect('/me/two-step');
});

it('lets them reach set-up and log out', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($auditor)->get('/me/two-step')->assertOk();
    $this->actingAs($auditor)->post('/logout')->assertRedirect('/login');
});

it('answers htmx with HX-Redirect', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($auditor)->get('/', ['HX-Request' => 'true'])
        ->assertNoContent()->assertHeader('HX-Redirect', '/me/two-step');
});

it('leaves a resident without two-step log-in alone', function () {
    $resident = Contact::factory()->inNoGroup()->inGroup('residents')->create();

    $this->actingAs($resident)->get('/')->assertOk();
});

it('sends a person who joins an officer group mid-session on their next click', function () {
    $person = Contact::factory()->inNoGroup()->inGroup('residents')->create();
    $this->actingAs($person)->get('/')->assertOk();

    StarterGroups::ensure('bookkeepers')->addMember($person, $person);

    $this->actingAs($person)->get('/')->assertRedirect('/me/two-step');
});

it('sends a person whose two-step log-in was reset to set-up even if they do not need it', function () {
    $resident = Contact::factory()->inNoGroup()->inGroup('residents')->create();
    TwoStepLogin::forceCreate(['contact_id' => $resident->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()])->withdraw('Reset');

    $this->actingAs($resident)->get('/')->assertRedirect('/me/two-step');
});

it('lets a leaving user whose two-step log-in was reset reach set-up', function () {
    $leaver = Contact::factory()->leavingUser()->create();
    TwoStepLogin::forceCreate(['contact_id' => $leaver->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()])->withdraw('Reset');

    $this->actingAs($leaver)->get('/me/two-step')->assertOk();
});

it('sends a module\'s officers to set-up when the module is switched on', function () {
    $group = AccessGroup::factory()->create(['name' => 'Period viewers']);
    $group->tick('view-wh-periods', null);
    $member = Contact::factory()->inNoGroup()->create();
    $group->addMember($member, $member);

    app(ModuleRegistry::class)->switchTo('workhours', false, 'test');
    $this->actingAs($member)->get('/')->assertOk();

    app(ModuleRegistry::class)->switchTo('workhours', true, 'test');
    $this->actingAs($member)->get('/')->assertRedirect('/me/two-step');
});

function requiredLoginFor(Contact $c, string $secret = 'JBSWY3DPEHPK3PXP'): TwoStepLogin
{
    return TwoStepLogin::forceCreate(['contact_id' => $c->id, 'secret' => $secret, 'confirmed_at' => now()]);
}

it('logs out a password-only session once the person sets up two-step log-in elsewhere', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $this->actingAs($auditor)->get('/me/two-step')->assertOk();

    // The officer sets up from their own session; this one never passed the second step.
    requiredLoginFor($auditor);

    $this->get('/me/two-step')->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Please log in again.']);
    $this->assertGuest();
    $entry = AuditEntry::query()->where('action', 'logout_forced')->latest('id')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->text())->toContain('was logged out because the session had not passed two-step log-in.');
});

it('logs out an older password-only session when a resident opts in, and tells htmx to go', function () {
    $resident = Contact::factory()->inNoGroup()->inGroup('residents')->create();
    $this->actingAs($resident)->get('/')->assertOk();

    requiredLoginFor($resident);

    $this->get('/', ['HX-Request' => 'true'])->assertNoContent()->assertHeader('HX-Redirect', '/login');
    $this->assertGuest();
});

it('keeps a session that set up two-step log-in itself working', function () {
    Mail::fake();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $this->actingAs($auditor)->get('/me/two-step')->assertOk();
    $secret = session('two_step.new_secret');

    $this->post('/me/two-step', ['code' => (new Google2FA)->getCurrentOtp($secret), 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');

    $this->get('/')->assertOk();
    $this->get('/')->assertOk();
    $this->assertAuthenticatedAs($auditor);
});

it('keeps a verified session working across requests', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    requiredLoginFor($auditor);

    $this->actingAsVerified($auditor)->get('/')->assertOk();
    $this->get('/audit')->assertOk();
    $this->get('/')->assertOk();
    $this->assertAuthenticatedAs($auditor);
});

it('logs out a session verified against a two-step log-in that was reset and set up again', function () {
    Mail::fake();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    requiredLoginFor($auditor);
    $this->actingAsVerified($auditor)->get('/')->assertOk();

    app(ResetTwoStep::class)->reset($auditor, null, 'Lost phone');
    requiredLoginFor($auditor, 'KRSXG5CTMVRXEZLU');

    $this->get('/')->assertRedirect('/login');
    $this->assertGuest();
});

it('keeps the session that sets up again after a reset', function () {
    Mail::fake();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    requiredLoginFor($auditor);
    $this->actingAsVerified($auditor)->get('/')->assertOk();

    app(ResetTwoStep::class)->reset($auditor, null, 'Lost phone');
    $this->get('/')->assertRedirect('/me/two-step');
    $this->get('/me/two-step')->assertOk();
    $secret = session('two_step.new_secret');
    $this->post('/me/two-step', ['code' => (new Google2FA)->getCurrentOtp($secret), 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');

    $this->get('/')->assertOk();
    $this->assertAuthenticatedAs($auditor);
});

it('sends nobody to set-up on a local copy with BMS_TWO_STEP_OFF', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    config(['bms.two_step_off' => true]);
    $this->app['env'] = 'local';

    $this->actingAs($auditor)->get('/')->assertOk();
});

it('ignores BMS_TWO_STEP_OFF anywhere but a local copy', function (string $environment) {
    $auditor = Contact::factory()->inGroup('auditors')->create();
    config(['bms.two_step_off' => true]);
    $this->app['env'] = $environment;

    $this->actingAs($auditor)->get('/')->assertRedirect('/me/two-step');
})->with(['staging', 'production', 'testing']);
