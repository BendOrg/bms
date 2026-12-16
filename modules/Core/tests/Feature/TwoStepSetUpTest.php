<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Modules\Core\Mail\TwoStepSetUp;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\RecoveryCodes;
use Modules\Core\TwoStep\SetUpTwoStep;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

const SETUP_TEST_SECRET = 'JBSWY3DPEHPK3PXP';

function setUpResident(): Contact
{
    return Contact::factory()->inGroup('residents')->create(['details_confirmed_at' => now()]);
}

function setUpLoginFor(Contact $c): TwoStepLogin
{
    return TwoStepLogin::create(['contact_id' => $c->id, 'secret' => SETUP_TEST_SECRET, 'confirmed_at' => now()]);
}

it('shows a QR code and the secret as text', function () {
    $this->actingAs(setUpResident())->get('/me/two-step')->assertOk()->assertSee('<svg', false)
        ->assertSee('Google Authenticator')->assertSee('Microsoft Authenticator')->assertSee('2FAS');

    $secret = session('two_step.new_secret');
    expect($secret)->toBeString();
    $this->get('/me/two-step')->assertSee(trim(chunk_split($secret, 4, ' ')));
    expect(session('two_step.new_secret'))->toBe($secret);
});

it('refuses a wrong code and saves nothing', function () {
    Mail::fake();
    $this->actingAs(setUpResident())->withSession(['two_step.new_secret' => SETUP_TEST_SECRET])
        ->post('/me/two-step', ['code' => '000000', 'current_password' => 'password'])->assertSessionHasErrors('code');

    expect(TwoStepLogin::count())->toBe(0);
    Mail::assertNothingSent();
});

it('sets up with a right code, shows ten codes once and mails the person', function () {
    Mail::fake();
    $c = setUpResident();
    $otp = (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET);

    $this->actingAs($c)->withSession(['two_step.new_secret' => SETUP_TEST_SECRET])
        ->post('/me/two-step', ['code' => $otp, 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');

    $page = $this->get('/me/two-step/codes')->assertOk()->assertSee('I have saved these codes')->assertSee('data-print', false);
    expect(preg_match_all('/\b[a-z0-9]{5}-[a-z0-9]{5}\b/', \Illuminate\Support\Str::after($page->getContent(), '<body')))->toBe(10);
    $this->get('/me/two-step/codes')->assertRedirect('/me');

    Mail::assertSent(TwoStepSetUp::class, fn ($m) => $m->hasTo($c->email));
    expect(TwoStepLogin::query()->current()->where('contact_id', $c->id)->count())->toBe(1)
        ->and(TwoStepLogin::currentFor($c)->codesLeft())->toBe(10);
    $this->get('/me/two-step')->assertRedirect('/me');
});

it('keeps exactly one two-step log-in when set-up is confirmed twice', function () {
    Mail::fake();
    $c = setUpResident();
    $step = intdiv(time(), 30);
    $setUp = app(SetUpTwoStep::class);

    expect($setUp->confirm($c, SETUP_TEST_SECRET, (new Google2FA)->oathTotp(SETUP_TEST_SECRET, $step)))->toHaveCount(10);
    expect(fn () => $setUp->confirm($c, SETUP_TEST_SECRET, (new Google2FA)->oathTotp(SETUP_TEST_SECRET, $step + 1)))->toThrow(DomainException::class);

    expect(TwoStepLogin::query()->current()->where('contact_id', $c->id)->count())->toBe(1);
});

it('offers no way to switch it off', function () {
    $c = setUpResident();
    setUpLoginFor($c);

    $this->actingAs($c)->get('/me')->assertOk()->assertSee('On since')->assertSee('recovery codes left')
        ->assertSee('ask a system admin to reset it')->assertDontSee('Switch off two-step');

    foreach (Route::getRoutes() as $route) {
        if (str_contains($route->uri(), 'me/two-step')) {
            expect($route->methods())->not->toContain('DELETE')->not->toContain('PATCH')->not->toContain('PUT');
        }
    }
});

it('invites a person without two-step log-in to set it up', function () {
    $this->actingAs(setUpResident())->get('/me')->assertOk()->assertSee('Two-step log-in')->assertSee('Set up two-step log-in')->assertSee('/me/two-step', false);
});

it('makes new recovery codes only with a current code', function () {
    $c = setUpResident();
    $login = setUpLoginFor($c);
    $rc = app(RecoveryCodes::class);
    $old = $rc->generate();
    $rc->store($login, $old);
    $this->actingAs($c);

    $this->post('/me/two-step/codes', ['code' => '000000'])->assertSessionHasErrors('code');
    expect($login->codesLeft())->toBe(10);

    $this->post('/me/two-step/codes', ['code' => (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET)])->assertRedirect('/me/two-step/codes');
    $this->get('/me/two-step/codes')->assertOk();
    expect($rc->use($login, $old[0]))->toBeFalse()->and($login->codesLeft())->toBe(10);
});

it('accepts an authenticator code once, even from a second copy of the row', function () {
    $login = setUpLoginFor(setUpResident());
    $otp = (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET);
    $other = TwoStepLogin::find($login->id);

    expect($login->acceptCode($otp))->toBeTrue()
        ->and($login->acceptCode($otp))->toBeFalse()
        ->and($other->acceptCode($otp))->toBeFalse();
});

it('shows nothing about two-step log-in on another person\'s page', function () {
    $carer = setUpResident();
    $child = Contact::factory()->caredForBy($carer)->create(['first_name' => 'Little', 'last_name' => 'One']);

    $this->actingAs($carer)->get("/me?person={$child->id}")->assertOk()->assertSee('Little')->assertDontSee('Two-step log-in');
});

it('still shows the codes when the set-up mail fails', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP down'));
    $c = setUpResident();

    $this->actingAs($c)->withSession(['two_step.new_secret' => SETUP_TEST_SECRET])
        ->post('/me/two-step', ['code' => (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET), 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');

    $page = $this->get('/me/two-step/codes')->assertOk();
    expect(preg_match_all('/\b[a-z0-9]{5}-[a-z0-9]{5}\b/', \Illuminate\Support\Str::after($page->getContent(), '<body')))->toBe(10)
        ->and(TwoStepLogin::query()->current()->where('contact_id', $c->id)->count())->toBe(1);
});

it('pauses new recovery codes after five wrong codes, audits each, and lifts the pause later', function () {
    $c = setUpResident();
    setUpLoginFor($c);
    $this->actingAs($c);

    for ($i = 0; $i < 5; $i++) {
        $this->post('/me/two-step/codes', ['code' => '000000'])->assertSessionHasErrors('code');
    }
    $right = (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET);
    $this->post('/me/two-step/codes', ['code' => $right])->assertRedirect('/me')
        ->assertSessionHasErrors(['code' => 'Too many wrong tries. Please wait 15 minutes and try again.']);

    expect(AuditEntry::where('action', 'two_step_failed')->count())->toBe(5);

    $this->travel(16)->minutes();
    $this->post('/me/two-step/codes', ['code' => (new Google2FA)->getCurrentOtp(SETUP_TEST_SECRET)])->assertRedirect('/me/two-step/codes');
});

it('tells the browser not to keep the set-up page or the recovery codes', function () {
    Mail::fake();
    $c = setUpResident();

    $setUp = $this->actingAs($c)->get('/me/two-step')->assertOk();
    expect($setUp->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    $this->post('/me/two-step', ['code' => (new Google2FA)->getCurrentOtp(session('two_step.new_secret')), 'current_password' => 'password'])->assertRedirect('/me/two-step/codes');
    $codes = $this->get('/me/two-step/codes')->assertOk();
    expect($codes->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});
