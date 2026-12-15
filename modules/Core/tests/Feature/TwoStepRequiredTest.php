<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;

uses(RefreshDatabase::class);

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
    TwoStepLogin::create(['contact_id' => $resident->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()])->withdraw('Reset');

    $this->actingAs($resident)->get('/')->assertRedirect('/me/two-step');
});

it('lets a leaving user whose two-step log-in was reset reach set-up', function () {
    $leaver = Contact::factory()->leavingUser()->create();
    TwoStepLogin::create(['contact_id' => $leaver->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()])->withdraw('Reset');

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
