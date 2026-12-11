<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

function actingAsLevel(AccessLevel $level): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

it('creates three users and sends three invitations whose links work', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Secretary);

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, neighbour\nBob, Ray, Bob@Example.org, Convenor\n\nCy, Dee, cy@example.org, House-sitter"])
        ->assertRedirect('/contacts')->assertSessionHasNoErrors();

    expect(Contact::query()->where('email', 'bob@example.org')->first()->access_level)->toBe(AccessLevel::Convenor);
    expect(Contact::query()->where('email', 'cy@example.org')->first()->access_level)->toBe(AccessLevel::HouseSitter);
    Mail::assertSent(Invitation::class, 3);
    expect(AuditEntry::query()->where('action', 'invite')->count())->toBe(3);

    $sent = Mail::sent(Invitation::class)->first(fn ($m) => $m->hasTo('ann@example.org'));
    expect($sent->url)->toContain('/password/set/');
    $this->post('/logout');
    $this->get($sent->url)->assertOk();

    parse_str(parse_url($sent->url, PHP_URL_QUERY), $query);
    $token = basename(parse_url($sent->url, PHP_URL_PATH));
    $this->post('/password/set', ['token' => $token, 'email' => $query['email'], 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    $this->post('/login', ['email' => 'ann@example.org', 'password' => 'a-long-enough-pass'])->assertRedirect('/');
});

it('creates nothing when one line is bad and names the line', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Treasurer);
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, neighbour\nBob, Ray, bob@example.org, wizard\nCy, Dee, cy@example.org, neighbour"])
        ->assertSessionHasErrors('batch');

    expect(session('errors')->first('batch'))->toContain('Line 2');
    expect(Contact::query()->count())->toBe($before);
    Mail::assertNothingSent();
});

it('refuses bad emails, duplicates in the batch and existing log-ins, ignoring case', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Treasurer);
    Contact::factory()->create(['email' => 'here@example.org']);
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "Ann, A, not-an-email, neighbour\nBo, B, dup@example.org, neighbour\nCy, C, DUP@example.org, neighbour\nDi, D, HERE@example.org, neighbour"])
        ->assertSessionHasErrors('batch');

    $messages = implode(' ', session('errors')->get('batch'));
    expect($messages)->toContain('Line 1')->toContain('Line 3')->toContain('Line 4')->not->toContain('Line 2');
    expect(Contact::query()->count())->toBe($before);
    Mail::assertNothingSent();
});

it('lets the treasurer and the secretary each invite, switch off and change another level', function (AccessLevel $level) {
    Mail::fake();
    $actor = actingAsLevel($level);
    $target = Contact::factory()->level(AccessLevel::Neighbour)->create();

    $this->post('/contacts/add-many', ['batch' => 'New, One, new@example.org, neighbour'])->assertRedirect('/contacts');

    $this->patch("/contacts/{$target->id}/level", ['access_level' => 'convenor'])->assertRedirect();
    expect($target->fresh()->access_level)->toBe(AccessLevel::Convenor);
    $entry = AuditEntry::query()->where('action', 'level_change')->first();
    expect($entry->user_id)->toBe($actor->id);
    expect($entry->before_values)->toMatchArray(['access_level' => 'neighbour']);
    expect($entry->after_values)->toMatchArray(['access_level' => 'convenor']);

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'Moved away'])->assertRedirect();
    expect($target->fresh()->active)->toBeFalse();
    expect(AuditEntry::query()->where('action', 'switch_off')->first()->summary)->toContain('Moved away');

    $this->patch("/contacts/{$target->id}/switch-on")->assertRedirect();
    expect($target->fresh()->active)->toBeTrue();
    expect(AuditEntry::query()->where('action', 'switch_on')->exists())->toBeTrue();
})->with([AccessLevel::Treasurer, AccessLevel::Secretary]);

it('refuses changing your own level', function (AccessLevel $level) {
    $actor = actingAsLevel($level);

    $this->patch("/contacts/{$actor->id}/level", ['access_level' => 'auditor'])->assertForbidden();
    expect($actor->fresh()->access_level)->toBe($level);
})->with([AccessLevel::Treasurer, AccessLevel::Secretary]);

it('refuses a switch-off without a reason', function () {
    actingAsLevel(AccessLevel::Secretary);
    $target = Contact::factory()->create();

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($target->fresh()->active)->toBeTrue();
});

it('swaps only the row for an htmx level change', function () {
    actingAsLevel(AccessLevel::Treasurer);
    $target = Contact::factory()->create(['first_name' => 'Row', 'last_name' => 'Person']);

    $this->patch("/contacts/{$target->id}/level", ['access_level' => 'auditor'], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Row Person')->assertDontSee('<html', false);
});

it('shows the add-many page to the treasurer and the secretary only', function () {
    foreach ([AccessLevel::Bookkeeper, AccessLevel::Neighbour, AccessLevel::Auditor, AccessLevel::Convenor] as $level) {
        $this->actingAs(Contact::factory()->level($level)->create())->get('/contacts/add-many')->assertForbidden();
    }
    $this->actingAs(Contact::factory()->level(AccessLevel::Secretary)->create())->get('/contacts/add-many')->assertOk()->assertSee('Add contacts');
    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create())->get('/contacts/add-many')->assertOk();
});

it('forbids invite, level and switch-off to a bookkeeper and a neighbour', function (AccessLevel $level) {
    Mail::fake();
    $this->actingAs(Contact::factory()->level($level)->create());
    $target = Contact::factory()->create();

    $this->post('/contacts/add-many', ['batch' => 'X, Y, x@example.org, neighbour'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/level", ['access_level' => 'auditor'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'x'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-on")->assertForbidden();
})->with([AccessLevel::Bookkeeper, AccessLevel::Neighbour]);

it('logs out a switched-off or withdrawn user on their next request', function () {
    $user = Contact::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();
    $user->forceFill(['active' => false])->save();
    $this->get('/')->assertRedirect('/login');

    $other = Contact::factory()->create();
    $this->actingAs($other)->get('/')->assertOk();
    $other->withdraw('Left the neighbourhood');
    $this->get('/')->assertRedirect('/login');
});

it('writes logout_forced when a switched-off user is logged out', function () {
    $user = Contact::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();
    $user->forceFill(['active' => false])->save();

    $this->get('/')->assertRedirect('/login');

    $entry = AuditEntry::query()->where('action', 'logout_forced')->firstOrFail();
    expect($entry->summary)->toContain('switched off');
});

it('renders the invitation with the link, a button and the 7-day text', function () {
    $html = (new Invitation('Ann Lee', 'Sam Secretary', 'https://bms.example.org/password/set/abc?email=ann%40example.org', 7))->render();

    expect($html)->toContain('https://bms.example.org/password/set/abc')->toContain('7 days')->toContain('Sam Secretary')->toContain('class="button');
});

it('keeps the log-ins and the other mails when one mail fails, and names the address', function () {
    config(['mail.default' => 'array']);
    $count = 0;
    Event::listen(MessageSending::class, function () use (&$count) {
        if (++$count === 2) {
            throw new RuntimeException('smtp down');
        }
    });
    actingAsLevel(AccessLevel::Secretary);
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "A, One, a@example.org, neighbour\nB, Two, b@example.org, neighbour\nC, Three, c@example.org, neighbour"])
        ->assertRedirect('/contacts');

    expect(Contact::query()->count())->toBe($before + 3);
    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(2);
    $failed = AuditEntry::query()->where('action', 'invite_mail_failed')->get();
    expect($failed)->toHaveCount(1);
    expect($failed->first()->summary)->toContain('b@example.org')->toContain('RuntimeException')->not->toContain('smtp down');
    expect(session('warning'))->toContain('b@example.org')->toContain('Send a new password link')->not->toContain('a@example.org');
});

it('resends an invitation while the password is not set', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Treasurer);
    $this->post('/contacts/add-many', ['batch' => 'Ann, Lee, ann@example.org, neighbour']);
    $ann = Contact::query()->where('email', 'ann@example.org')->first();
    $this->get("/contacts/{$ann->id}")->assertSee('Send a new password link');

    $this->post("/contacts/{$ann->id}/password-link")->assertRedirect("/contacts/{$ann->id}");

    Mail::assertSent(Invitation::class, 2);
    expect(AuditEntry::query()->where('action', 'invite_resent')->count())->toBe(1);
    $mail = Mail::sent(Invitation::class)->last();
    $token = basename(parse_url($mail->url, PHP_URL_PATH));
    $this->post('/logout');
    $this->post('/password/set', ['token' => $token, 'email' => 'ann@example.org', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    expect($ann->fresh()->password_set_at)->not->toBeNull();

    actingAsLevel(AccessLevel::Treasurer);
    $this->get("/contacts/{$ann->id}")->assertSee('Send a new password link');
});

it('forbids resend to a bookkeeper', function () {
    Mail::fake();
    $target = Contact::factory()->create(['invited_at' => now()]);
    actingAsLevel(AccessLevel::Bookkeeper);

    $this->post("/contacts/{$target->id}/password-link")->assertForbidden();
    Mail::assertNothingSent();
});

it('forbids the htmx row routes to a neighbour', function () {
    $this->actingAs(Contact::factory()->level(AccessLevel::Neighbour)->create());
    $target = Contact::factory()->create();
    $hx = ['HX-Request' => 'true'];

    $this->patch("/contacts/{$target->id}/level", ['access_level' => 'auditor'], $hx)->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'x'], $hx)->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-on", [], $hx)->assertForbidden();
    $this->post("/contacts/{$target->id}/password-link", [], $hx)->assertForbidden();
});

it('returns the row with the error for an htmx switch-off without a reason', function () {
    actingAsLevel(AccessLevel::Secretary);
    $target = Contact::factory()->create(['first_name' => 'Row', 'last_name' => 'Person']);

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => ''], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Row Person')->assertSee('Give a reason')->assertDontSee('<html', false);
    expect($target->fresh()->active)->toBeTrue();
});

it('sends a working new password link after a password was set, and the old link stops working', function () {
    Mail::fake();
    $user = Contact::factory()->create(['email' => 'bo@example.org', 'password_set_at' => now()]);
    $oldToken = Password::createToken($user);
    actingAsLevel(AccessLevel::Secretary);

    $this->post("/contacts/{$user->id}/password-link")->assertRedirect("/contacts/{$user->id}");

    Mail::assertSent(PasswordLink::class, 1);
    Mail::assertNotSent(Invitation::class);
    $mail = Mail::sent(PasswordLink::class)->first();
    expect($mail->days)->toBe(7)->and($mail->render())->toContain('class="button');
    expect(AuditEntry::query()->where('action', 'password_link_sent')->count())->toBe(1);
    $new = basename(parse_url($mail->url, PHP_URL_PATH));
    $this->post('/logout');

    $this->post('/password/set', ['token' => $oldToken, 'email' => 'bo@example.org', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertSessionHasErrors('email');
    $this->post('/password/set', ['token' => $new, 'email' => 'bo@example.org', 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    $this->post('/password/set', ['token' => $new, 'email' => 'bo@example.org', 'password' => 'another-long-pass-1', 'password_confirmation' => 'another-long-pass-1'])
        ->assertSessionHasErrors('email');
});

it('refuses a password link for a switched-off or withdrawn log-in', function () {
    Mail::fake();
    $off = Contact::factory()->create(['active' => false, 'password_set_at' => now()]);
    $gone = Contact::factory()->create(['password_set_at' => now()]);
    $gone->withdraw('Left');
    actingAsLevel(AccessLevel::Secretary);

    $this->post("/contacts/{$off->id}/password-link")->assertStatus(422);
    $this->post("/contacts/{$gone->id}/password-link")->assertStatus(422);
    Mail::assertNothingSent();
});

it('forbids a password link to a bookkeeper', function () {
    Mail::fake();
    $target = Contact::factory()->create(['password_set_at' => now()]);
    actingAsLevel(AccessLevel::Bookkeeper);

    $this->post("/contacts/{$target->id}/password-link")->assertForbidden();
    Mail::assertNothingSent();
});

it('audits a failed password link mail with the exception class only', function () {
    config(['mail.default' => 'array']);
    Event::listen(MessageSending::class, fn () => throw new RuntimeException('smtp down'));
    $target = Contact::factory()->create(['password_set_at' => now()]);
    actingAsLevel(AccessLevel::Secretary);

    $this->post("/contacts/{$target->id}/password-link")->assertRedirect("/contacts/{$target->id}");

    $entry = AuditEntry::query()->where('action', 'password_link_failed')->firstOrFail();
    expect($entry->summary)->toContain('RuntimeException')->not->toContain('smtp down');
    expect(AuditEntry::query()->where('action', 'password_link_sent')->exists())->toBeFalse();
});

it('redirects a guest from the contacts page to the log-in page', function () {
    $this->get('/contacts')->assertRedirect('/login');
});
