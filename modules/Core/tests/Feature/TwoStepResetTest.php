<?php

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Core\Mail\TwoStepWasReset;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\RecoveryCodes;
use Modules\Core\TwoStep\ResetTwoStep;
use Modules\Core\TwoStep\TwoStepRule;

function resetLoginFor(Contact $c): TwoStepLogin
{
    return TwoStepLogin::forceCreate(['contact_id' => $c->id, 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now()]);
}

it('shows the state on the contact page', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    resetLoginFor($auditor);

    $this->actingAs($admin)->get("/contacts/{$auditor->id}")->assertOk()
        ->assertSee('on since')->assertSee('>Required</span>', false)->assertDontSee('Required because of')->assertSee('Reset two-step log-in');
});

it('says not set up when there is no two-step log-in', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();

    $this->actingAs($admin)->get("/contacts/{$auditor->id}")->assertSee('not set up')->assertDontSee('Reset two-step log-in');
});

it('lets a system admin reset someone with a reason, audits it and mails them', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    $login = resetLoginFor($auditor);
    app(RecoveryCodes::class)->store($login, app(RecoveryCodes::class)->generate());

    $this->actingAs($admin)->post("/contacts/{$auditor->id}/two-step/reset", ['reason' => 'Lost phone'])->assertRedirect();

    expect(TwoStepLogin::currentFor($auditor))->toBeNull()
        ->and($login->fresh()->recoveryCodes()->count())->toBe(0);
    $entry = AuditEntry::where('action', 'two_step_reset')->latest('id')->first();
    expect($entry)->not->toBeNull()->and($entry->text())->toContain('Lost phone');
    Mail::assertSent(TwoStepWasReset::class, fn ($m) => $m->hasTo($auditor->email));
});

it('refuses a reset by anyone but a system admin', function () {
    $finance = Contact::factory()->inGroup('finance-team')->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    resetLoginFor($auditor);

    $this->actingAs($finance)->post("/contacts/{$auditor->id}/two-step/reset", ['reason' => 'x'])->assertForbidden();
    expect(TwoStepLogin::currentFor($auditor))->not->toBeNull();
});

it('refuses a system admin resetting their own', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    resetLoginFor($admin);

    $this->actingAs($admin)->post("/contacts/{$admin->id}/two-step/reset", ['reason' => 'x'])->assertForbidden();
    expect(fn () => app(ResetTwoStep::class)->reset($admin, $admin, 'x'))->toThrow(DomainException::class);
});

it('refuses to reset when there is no two-step log-in', function () {
    $auditor = Contact::factory()->inGroup('auditors')->create();

    expect(fn () => app(ResetTwoStep::class)->reset($auditor, null, 'x'))->toThrow(DomainException::class);
});

it('makes the person set up again at next log-in even if they do not need it', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $resident = Contact::factory()->inNoGroup()->inGroup('residents')->create();
    resetLoginFor($resident);

    $this->actingAs($admin)->post("/contacts/{$resident->id}/two-step/reset", ['reason' => 'Lost phone']);

    expect(app(TwoStepRule::class)->mustSetUp($resident))->toBeTrue();
});

it('resets from the server and says so', function () {
    Mail::fake();
    $c = Contact::factory()->inGroup('auditors')->create();
    resetLoginFor($c);

    $this->artisan('bms:reset-two-step', ['email' => $c->email, 'reason' => 'Lost phone'])->assertSuccessful();

    expect(AuditEntry::where('action', 'two_step_reset')->latest('id')->first()->text())->toContain('from the server');
    Mail::assertSent(TwoStepWasReset::class);
});

it('refuses the command for an email without two-step log-in', function () {
    $c = Contact::factory()->inGroup('auditors')->create();

    $this->artisan('bms:reset-two-step', ['email' => $c->email, 'reason' => 'x'])
        ->expectsOutputToContain('no two-step log-in')->assertFailed();
});

it('refuses the command for an unknown email and for a contact without a log-in', function () {
    $this->artisan('bms:reset-two-step', ['email' => 'nobody@example.test', 'reason' => 'x'])
        ->expectsOutputToContain('No contact has the email')->assertFailed();

    $c = Contact::factory()->withoutLogin()->create(['email' => 'nolog@example.test']);
    $this->artisan('bms:reset-two-step', ['email' => $c->email, 'reason' => 'x'])
        ->expectsOutputToContain('has no log-in')->assertFailed();
});

it('keeps the reset form behind a button', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $auditor = Contact::factory()->inGroup('auditors')->create();
    resetLoginFor($auditor);

    $html = $this->actingAs($admin)->get("/contacts/{$auditor->id}")->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"reset-two-step-{$auditor->id}\"")
        ->and(Str::before($html, "<dialog id=\"reset-two-step-{$auditor->id}\""))->not->toContain('aria-label="Reason for resetting');
});

it('keeps the new recovery codes form behind a button and opens it again when the code is refused', function () {
    $person = Contact::factory()->inGroup('auditors')->create();
    resetLoginFor($person);
    $this->actingAs($person);

    $html = $this->get('/me')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="renew-recovery-codes"')
        ->and(Str::before($html, '<dialog id="renew-recovery-codes"'))->not->toContain('name="code"');
    $this->followingRedirects()->from('/me')->post('/me/two-step/codes', ['code' => '000000', 'dialog' => 'renew-recovery-codes'])
        ->assertOk()->assertSee('<dialog id="renew-recovery-codes" data-open-on-load', false);
});
