<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

beforeEach(fn () => StarterGroups::ensureAll());

function actingAsSystemAdmin(): Contact
{
    $user = Contact::factory()->systemAdmin()->create();
    test()->actingAs($user);

    return $user;
}

function actingAsGroup(string $group): Contact
{
    $user = Contact::factory()->inGroup($group)->create();
    test()->actingAs($user);

    return $user;
}

it('creates three users and sends three invitations that carry no link, and the person sets a password through Forgot your password?', function () {
    Mail::fake();
    actingAsSystemAdmin();

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, residents\nBob, Ray, Bob@Example.org, Residents\n\nCy, Dee, cy@example.org, RESIDENTS\nDi, Doe, , none"])
        ->assertRedirect('/contacts')->assertSessionHasNoErrors();

    expect(Contact::query()->where('email', 'bob@example.org')->first()->login)->toBe(LoginKind::User);
    expect(Contact::query()->where('email', 'cy@example.org')->first()->login)->toBe(LoginKind::User);
    expect(Contact::query()->where('first_name', 'Di')->sole()->login)->toBe(LoginKind::None);
    Mail::assertSent(Invitation::class, 3);
    expect(AuditEntry::query()->where('action', 'invite')->count())->toBe(3);

    $sent = Mail::sent(Invitation::class)->first(fn ($m) => $m->hasTo('ann@example.org'));
    $html = $sent->render();
    expect($html)->not->toContain('/password/set/')->toContain(route('core.login'))->toContain('Forgot your password?');
    expect(DB::table('password_reset_tokens')->count())->toBe(0);

    $this->post('/logout');
    $this->post('/password/forgot', ['email' => 'ann@example.org'])->assertRedirect('/password/forgot');
    $link = Mail::sent(PasswordLink::class)->first();
    parse_str(parse_url($link->url, PHP_URL_QUERY), $query);
    $token = basename(parse_url($link->url, PHP_URL_PATH));
    $this->post('/password/set', ['token' => $token, 'email' => $query['email'], 'password' => 'a-long-enough-pass', 'password_confirmation' => 'a-long-enough-pass'])
        ->assertRedirect('/login');
    $this->post('/login', ['email' => 'ann@example.org', 'password' => 'a-long-enough-pass'])->assertRedirect('/');
});

it('puts each new log-in into the access groups its line names, separated by spaces', function () {
    Mail::fake();
    $admin = actingAsSystemAdmin();

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, residents  convenors\nBo, Ray, bo@example.org, Auditors"])
        ->assertRedirect('/contacts')->assertSessionHasNoErrors();

    $ann = Contact::query()->where('email', 'ann@example.org')->sole();
    $bo = Contact::query()->where('email', 'bo@example.org')->sole();
    expect($ann->accessGroups->pluck('key')->all())->toBe(['convenors', 'residents'])
        ->and($bo->accessGroups->pluck('key')->all())->toBe(['auditors']);
    expect(AuditEntry::query()->where('action', 'create')->where('subject_type', AccessGroupMember::class)->get()
        ->contains(fn ($e) => $e->text() === "{$ann->name} was added to Convenors by {$admin->name}."))->toBeTrue();
    $this->get('/contacts?group=convenors')->assertSee($ann->list_name)->assertDontSee($bo->list_name);
});

it('names the line and the key that is no access group, and refuses a withdrawn group', function () {
    Mail::fake();
    actingAsSystemAdmin();
    $old = AccessGroup::factory()->create(['key' => 'old-team']);
    $old->withdraw('Gone');

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, residents\nBo, Ray, bo@example.org, residents gardeners\nCy, Dee, cy@example.org, old-team"])
        ->assertSessionHasErrors('batch');

    expect(session('errors')->get('batch'))->toBe([
        "Line 2: there is no access group 'gardeners'.",
        "Line 3: there is no access group 'old-team'.",
    ]);
    expect(Contact::query()->where('email', 'ann@example.org')->exists())->toBeFalse();
    Mail::assertNothingSent();
});

it('creates nothing when one line is bad and names the line', function () {
    Mail::fake();
    actingAsSystemAdmin();
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, residents\nBob, Ray, bob@example.org, maybe\nCy, Dee, cy@example.org, residents"])
        ->assertSessionHasErrors('batch');

    expect(session('errors')->first('batch'))->toContain('Line 2');
    expect(Contact::query()->count())->toBe($before);
    Mail::assertNothingSent();
});

it('refuses bad emails, duplicates in the batch and existing log-ins, ignoring case', function () {
    Mail::fake();
    actingAsSystemAdmin();
    Contact::factory()->create(['email' => 'here@example.org']);
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "Ann, A, not-an-email, residents\nBo, B, dup@example.org, residents\nCy, C, DUP@example.org, residents\nDi, D, HERE@example.org, residents"])
        ->assertSessionHasErrors('batch');

    $messages = implode(' ', session('errors')->get('batch'));
    expect($messages)->toContain('Line 1')->toContain('Line 3')->toContain('Line 4')->not->toContain('Line 2');
    expect(Contact::query()->count())->toBe($before);
    Mail::assertNothingSent();
});

it('lets a system admin invite, make a system admin, switch off and on, and end a log-in', function () {
    Mail::fake();
    $actor = actingAsSystemAdmin();
    $target = Contact::factory()->inGroup('residents')->create();

    $this->post('/contacts/add-many', ['batch' => 'New, One, new@example.org, residents'])->assertRedirect('/contacts');
    expect(Contact::query()->where('email', 'new@example.org')->sole()->login)->toBe(LoginKind::User);

    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertRedirect();
    expect($target->fresh()->login)->toBe(LoginKind::SystemAdmin);
    $entry = AuditEntry::query()->where('action', 'login_change')->first();
    expect($entry->user_id)->toBe($actor->id);
    expect($entry->before_values)->toMatchArray(['login' => 'user']);
    expect($entry->after_values)->toMatchArray(['login' => 'system_admin']);

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'Moved away'])->assertRedirect();
    expect($target->fresh()->active)->toBeFalse();
    expect(AuditEntry::query()->where('action', 'switch_off')->first()->summary)->toContain('Moved away');

    $this->patch("/contacts/{$target->id}/switch-on")->assertRedirect();
    expect($target->fresh()->active)->toBeTrue();
    expect(AuditEntry::query()->where('action', 'switch_on')->exists())->toBeTrue();

    $this->post("/contacts/{$target->id}/login", ['login' => 'none'])->assertRedirect();
    expect($target->fresh()->hasLogin())->toBeFalse()
        ->and($target->fresh()->login_email)->toBeNull()
        ->and(app(Access::class)->abilitiesOf($target))->toBe([]);
});

it('gives a contact without a log-in a user log-in and sends the invitation', function () {
    Mail::fake();
    actingAsSystemAdmin();
    $contact = Contact::factory()->withoutLogin()->create(['email' => 'Ann@Example.org']);

    $this->post("/contacts/{$contact->id}/login", ['login' => 'user'])->assertRedirect("/contacts/{$contact->id}");

    expect($contact->fresh()->login)->toBe(LoginKind::User)->and($contact->fresh()->email)->toBe('ann@example.org');
    Mail::assertSent(Invitation::class, 1);
});

it('refuses a leaving user as a kind a system admin can set', function () {
    actingAsSystemAdmin();
    $target = Contact::factory()->create();

    $this->post("/contacts/{$target->id}/login", ['login' => 'leaving_user'])->assertSessionHasErrors('login');
    expect($target->fresh()->login)->toBe(LoginKind::User);
});

it('lets a system admin bring a leaving user back as a user, switched on and with no day they left', function () {
    actingAsSystemAdmin();
    $back = Contact::factory()->leavingUser()->create(['active' => false, 'left_on' => '2026-01-01']);

    $this->post("/contacts/{$back->id}/login", ['login' => 'user'])->assertRedirect();

    expect($back->fresh()->login)->toBe(LoginKind::User)->and($back->fresh()->active)->toBeTrue()->and($back->fresh()->left_on)->toBeNull();
});

it('refuses a system admin changing their own log-in', function () {
    $actor = actingAsSystemAdmin();

    $this->post("/contacts/{$actor->id}/login", ['login' => 'user'])->assertForbidden();
    $this->post("/contacts/{$actor->id}/login", ['login' => 'none'])->assertForbidden();
    expect($actor->fresh()->login)->toBe(LoginKind::SystemAdmin);
});

it('refuses a switch-off without a reason', function () {
    actingAsSystemAdmin();
    $target = Contact::factory()->create();

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($target->fresh()->active)->toBeTrue();
});

it('swaps only the panel for an htmx log-in change', function () {
    actingAsSystemAdmin();
    $target = Contact::factory()->create(['first_name' => 'Row', 'last_name' => 'Person']);

    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Log-in: System admin')->assertDontSee('<html', false);
});

it('shows the add-many page to whoever may add contacts', function () {
    foreach (['bookkeepers', 'residents', 'auditors', 'convenors'] as $group) {
        $this->actingAs(Contact::factory()->inGroup($group)->create())->get('/contacts/add-many')->assertForbidden();
    }
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())->get('/contacts/add-many')->assertOk()->assertSee('Add contacts');
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/contacts/add-many')->assertOk();
    $this->actingAs(Contact::factory()->systemAdmin()->create())->get('/contacts/add-many')->assertOk();
});

it('lets the Admin Team add contacts without log-ins, but give no log-in', function () {
    Mail::fake();
    actingAsGroup('admin-team');

    $this->post('/contacts/add-many', ['batch' => "Ann, Lee, ann@example.org, none\nBob, Ray, bob@example.org, residents"])
        ->assertSessionHasErrors(['batch' => 'Line 2: only a system admin can give a log-in.']);
    expect(Contact::query()->where('email', 'ann@example.org')->exists())->toBeFalse();

    $this->post('/contacts/add-many', ['batch' => 'Ann, Lee, ann@example.org, none'])->assertRedirect('/contacts')->assertSessionHasNoErrors();
    expect(Contact::query()->where('email', 'ann@example.org')->sole()->hasLogin())->toBeFalse();
    Mail::assertNothingSent();
});

it('forbids adding many to a bookkeeper and a resident', function (string $group) {
    $this->actingAs(Contact::factory()->inGroup($group)->create());

    $this->post('/contacts/add-many', ['batch' => 'X, Y, x@example.org, none'])->assertForbidden();
})->with(['bookkeepers', 'residents']);

it('forbids every log-in control to anyone but a system admin', function (string $group) {
    Mail::fake();
    $this->actingAs(Contact::factory()->inGroup($group)->create());
    $target = Contact::factory()->create();
    $none = Contact::factory()->withoutLogin()->create();

    $this->post("/contacts/{$none->id}/login", ['login' => 'user'])->assertForbidden();
    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'])->assertForbidden();
    $this->post("/contacts/{$target->id}/login", ['login' => 'none'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'x'])->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-on")->assertForbidden();
    expect($none->fresh()->hasLogin())->toBeFalse()->and($target->fresh()->login)->toBe(LoginKind::User);
    Mail::assertNothingSent();
})->with(['finance-team', 'admin-team', 'bookkeepers', 'residents']);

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

it('renders the invitation with the log-in page address and no link to set a password', function () {
    $html = (new Invitation('Ann Lee', 'Sam Secretary', 'https://bms.example.org/login'))->render();

    expect($html)->toContain('https://bms.example.org/login')->toContain('Sam Secretary')->toContain('class="button')
        ->toContain('Open the log-in page')->toContain('Forgot your password?')->toContain('enter this email address')
        ->not->toContain('/password/set')->not->toContain('24 hours')->not->toContain('system admin');
});

it('keeps the log-ins and the other mails when one mail fails, and names the address', function () {
    config(['mail.default' => 'array']);
    $count = 0;
    Event::listen(MessageSending::class, function () use (&$count) {
        if (++$count === 2) {
            throw new RuntimeException('smtp down');
        }
    });
    actingAsSystemAdmin();
    $before = Contact::query()->count();

    $this->post('/contacts/add-many', ['batch' => "A, One, a@example.org, residents\nB, Two, b@example.org, residents\nC, Three, c@example.org, residents"])
        ->assertRedirect('/contacts');

    expect(Contact::query()->count())->toBe($before + 3);
    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(2);
    $failed = AuditEntry::query()->where('action', 'invite_mail_failed')->get();
    expect($failed)->toHaveCount(1);
    expect($failed->first()->text())->toContain('b@example.org')->toContain('RuntimeException')->not->toContain('smtp down');
    expect(session('warning'))->toContain('b@example.org')->toEndWith('Tell them to use Forgot your password? on the log-in page.')->not->toContain('a@example.org');
});

it('has no password-link route, and the log-in panel offers no button for it', function () {
    Mail::fake();
    actingAsSystemAdmin();
    $this->post('/contacts/add-many', ['batch' => 'Ann, Lee, ann@example.org, residents']);
    $ann = Contact::query()->where('email', 'ann@example.org')->first();

    $this->get("/contacts/{$ann->id}")->assertOk()->assertDontSee('Send a new password link')->assertDontSee('password-link', false);
    expect(in_array($this->post("/contacts/{$ann->id}/password-link")->status(), [404, 405]))->toBeTrue();

    Mail::assertSent(Invitation::class, 1);
    Mail::assertNotSent(PasswordLink::class);
});

it('forbids the htmx row routes to a neighbour', function () {
    $this->actingAs(Contact::factory()->inGroup('residents')->create());
    $target = Contact::factory()->create();
    $hx = ['HX-Request' => 'true'];

    $this->post("/contacts/{$target->id}/login", ['login' => 'system_admin'], $hx)->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => 'x'], $hx)->assertForbidden();
    $this->patch("/contacts/{$target->id}/switch-on", [], $hx)->assertForbidden();
});

it('returns the row with the error for an htmx switch-off without a reason', function () {
    actingAsSystemAdmin();
    $target = Contact::factory()->create(['first_name' => 'Row', 'last_name' => 'Person']);

    $this->patch("/contacts/{$target->id}/switch-off", ['reason' => ''], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Row Person')->assertSee('Give a reason')->assertDontSee('<html', false);
    expect($target->fresh()->active)->toBeTrue();
});

it('sends the invitation again when a system admin corrects an unused invitation email', function () {
    Mail::fake();
    $admin = actingAsSystemAdmin();
    $user = Contact::factory()->create(['email' => 'typo@example.org', 'password_set_at' => null, 'invited_at' => now()->subDays(3)]);

    $this->patch("/contacts/{$user->id}/edit", ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'right@example.org'])
        ->assertSessionHasNoErrors();

    Mail::assertSent(Invitation::class, fn ($m) => $m->hasTo('right@example.org') && $m->inviter === $admin->name);
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('typo@example.org'));
    $entry = AuditEntry::query()->where('action', 'invite_resent')->sole();
    expect($entry->text())->toBe("{$admin->name} sent {$user->name} (right@example.org) a new invitation.");
    expect(Carbon\Carbon::parse($user->fresh()->invited_at)->isToday())->toBeTrue();
});

it('sends no invitation to a switched-off unused log-in whose email is corrected', function () {
    Mail::fake();
    actingAsSystemAdmin();
    $user = Contact::factory()->create(['email' => 'typo@example.org', 'password_set_at' => null, 'active' => false]);

    $this->patch("/contacts/{$user->id}/edit", ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'right@example.org'])
        ->assertSessionHasNoErrors();

    Mail::assertNotSent(Invitation::class);
    expect($user->fresh()->email)->toBe('right@example.org')
        ->and(AuditEntry::query()->where('action', 'invite_resent')->exists())->toBeFalse();
});

it('audits a failed resend and leaves invited_at alone when a corrected email cannot be invited', function () {
    config(['mail.default' => 'array']);
    Event::listen(MessageSending::class, function ($event) {
        if (str_contains($event->message->getSubject(), 'log-in') && $event->message->getTo()[0]->getAddress() === 'right@example.org') {
            throw new RuntimeException('smtp down');
        }
    });
    actingAsSystemAdmin();
    $invitedAt = now()->subDays(3)->startOfSecond();
    $user = Contact::factory()->create(['email' => 'typo@example.org', 'password_set_at' => null, 'invited_at' => $invitedAt]);

    $this->patch("/contacts/{$user->id}/edit", ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'right@example.org'])
        ->assertSessionHasNoErrors();

    expect(AuditEntry::query()->where('action', 'invite_resent')->exists())->toBeFalse();
    expect(AuditEntry::query()->where('action', 'invite_mail_failed')->sole()->text())->toContain('right@example.org')->toContain('RuntimeException');
    expect(Carbon\Carbon::parse($user->fresh()->invited_at)->equalTo($invitedAt))->toBeTrue();
});

it('tells the system admin when the invitation to a corrected email could not be sent', function () {
    config(['mail.default' => 'array']);
    Event::listen(MessageSending::class, function ($event) {
        if (str_contains($event->message->getSubject(), 'log-in') && $event->message->getTo()[0]->getAddress() === 'right@example.org') {
            throw new RuntimeException('smtp down');
        }
    });
    actingAsSystemAdmin();
    $user = Contact::factory()->create(['email' => 'typo@example.org', 'password_set_at' => null, 'invited_at' => now()->subDays(3)]);

    $this->patch("/contacts/{$user->id}/edit", ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'right@example.org'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('warning', "{$user->name} is saved, but the invitation could not be sent to right@example.org. Tell them to use Forgot your password? on the log-in page.")
        ->assertSessionMissing('status');
});

it('sends no invitation when a log-in with a password changes its email', function () {
    Mail::fake();
    $user = Contact::factory()->create(['email' => 'old@example.org', 'password_set_at' => now()]);

    $this->actingAs($user)->post('/me/email', ['email' => 'new@example.org', 'current_password' => 'password'])->assertSessionHasNoErrors();
    Mail::assertSent(ConfirmLoginEmail::class, function ($m) {
        $this->post(parse_url($m->url, PHP_URL_PATH))->assertRedirect('/me');

        return $m->hasTo('new@example.org');
    });

    Mail::assertNotSent(Invitation::class);
    Mail::assertSent(LoginEmailChanged::class, fn ($m) => $m->hasTo('old@example.org'));
    expect(AuditEntry::query()->where('action', 'invite_resent')->exists())->toBeFalse();
});

it('audits a failed invitation mail with the exception class only', function () {
    config(['mail.default' => 'array']);
    Event::listen(MessageSending::class, fn () => throw new RuntimeException('smtp down'));
    $admin = actingAsSystemAdmin();
    $target = Contact::factory()->withoutLogin()->create(['email' => 'ann@example.org']);

    $this->post("/contacts/{$target->id}/login", ['login' => 'user'])->assertRedirect("/contacts/{$target->id}");

    $entry = AuditEntry::query()->where('action', 'invite_mail_failed')->firstOrFail();
    expect($entry->summary)->toContain('RuntimeException')->not->toContain('smtp down');
    expect(session('warning'))->toContain('Tell them to use Forgot your password? on the log-in page.');
});

it('redirects a guest from the contacts page to the log-in page', function () {
    $this->get('/contacts')->assertRedirect('/login');
});
