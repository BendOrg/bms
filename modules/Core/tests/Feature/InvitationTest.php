<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\AuditEntry;

uses(RefreshDatabase::class);

function actingAsLevel(AccessLevel $level): User
{
    $user = User::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

it('creates three users and sends three invitations whose links work', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Secretary);

    $this->post('/logins/invite', ['batch' => "Ann Lee, ann@example.org, neighbour\nBob Ray, Bob@Example.org, Convenor\n\nCy Dee, cy@example.org, House-sitter"])
        ->assertRedirect('/logins')->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'bob@example.org')->first()->access_level)->toBe(AccessLevel::Convenor);
    expect(User::query()->where('email', 'cy@example.org')->first()->access_level)->toBe(AccessLevel::HouseSitter);
    Mail::assertQueued(Invitation::class, 3);
    expect(AuditEntry::query()->where('action', 'invite')->count())->toBe(3);

    $sent = Mail::queued(Invitation::class)->first(fn ($m) => $m->hasTo('ann@example.org'));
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
    $before = User::query()->count();

    $this->post('/logins/invite', ['batch' => "Ann Lee, ann@example.org, neighbour\nBob Ray, bob@example.org, wizard\nCy Dee, cy@example.org, neighbour"])
        ->assertSessionHasErrors('batch');

    expect(session('errors')->first('batch'))->toContain('Line 2');
    expect(User::query()->count())->toBe($before);
    Mail::assertNothingQueued();
});

it('refuses bad emails, duplicates in the batch and existing log-ins, ignoring case', function () {
    Mail::fake();
    actingAsLevel(AccessLevel::Treasurer);
    User::factory()->create(['email' => 'here@example.org']);
    $before = User::query()->count();

    $this->post('/logins/invite', ['batch' => "A, not-an-email, neighbour\nB, dup@example.org, neighbour\nC, DUP@example.org, neighbour\nD, HERE@example.org, neighbour"])
        ->assertSessionHasErrors('batch');

    $messages = implode(' ', session('errors')->get('batch'));
    expect($messages)->toContain('Line 1')->toContain('Line 3')->toContain('Line 4')->not->toContain('Line 2');
    expect(User::query()->count())->toBe($before);
    Mail::assertNothingQueued();
});

it('lets the treasurer and the secretary each invite, switch off and change another level', function (AccessLevel $level) {
    Mail::fake();
    $actor = actingAsLevel($level);
    $target = User::factory()->level(AccessLevel::Neighbour)->create();

    $this->post('/logins/invite', ['batch' => 'New One, new@example.org, neighbour'])->assertRedirect('/logins');

    $this->patch("/logins/{$target->id}/level", ['access_level' => 'convenor'])->assertRedirect();
    expect($target->fresh()->access_level)->toBe(AccessLevel::Convenor);
    $entry = AuditEntry::query()->where('action', 'level_change')->first();
    expect($entry->user_id)->toBe($actor->id);
    expect($entry->before_values)->toMatchArray(['access_level' => 'neighbour']);
    expect($entry->after_values)->toMatchArray(['access_level' => 'convenor']);

    $this->patch("/logins/{$target->id}/switch-off", ['reason' => 'Moved away'])->assertRedirect();
    expect($target->fresh()->active)->toBeFalse();
    expect(AuditEntry::query()->where('action', 'switch_off')->first()->summary)->toContain('Moved away');

    $this->patch("/logins/{$target->id}/switch-on")->assertRedirect();
    expect($target->fresh()->active)->toBeTrue();
    expect(AuditEntry::query()->where('action', 'switch_on')->exists())->toBeTrue();
})->with([AccessLevel::Treasurer, AccessLevel::Secretary]);

it('refuses changing your own level', function (AccessLevel $level) {
    $actor = actingAsLevel($level);

    $this->patch("/logins/{$actor->id}/level", ['access_level' => 'auditor'])->assertForbidden();
    expect($actor->fresh()->access_level)->toBe($level);
})->with([AccessLevel::Treasurer, AccessLevel::Secretary]);

it('refuses a switch-off without a reason', function () {
    actingAsLevel(AccessLevel::Secretary);
    $target = User::factory()->create();

    $this->patch("/logins/{$target->id}/switch-off", ['reason' => ' '])->assertSessionHasErrors('reason');
    expect($target->fresh()->active)->toBeTrue();
});

it('swaps only the row for an htmx level change', function () {
    actingAsLevel(AccessLevel::Treasurer);
    $target = User::factory()->create(['name' => 'Row Person']);

    $this->patch("/logins/{$target->id}/level", ['access_level' => 'auditor'], ['HX-Request' => 'true'])
        ->assertOk()->assertSee('Row Person')->assertDontSee('<html', false);
});

it('shows the page to the treasurer and the secretary only', function () {
    foreach ([AccessLevel::Bookkeeper, AccessLevel::Neighbour, AccessLevel::Auditor, AccessLevel::Convenor] as $level) {
        $this->actingAs(User::factory()->level($level)->create())->get('/logins')->assertForbidden();
    }
    $this->actingAs(User::factory()->level(AccessLevel::Secretary)->create())->get('/logins')->assertOk()->assertSee('Log-ins');
});

it('forbids invite, level and switch-off to a bookkeeper and a neighbour', function (AccessLevel $level) {
    Mail::fake();
    $this->actingAs(User::factory()->level($level)->create());
    $target = User::factory()->create();

    $this->post('/logins/invite', ['batch' => 'X, x@example.org, neighbour'])->assertForbidden();
    $this->patch("/logins/{$target->id}/level", ['access_level' => 'auditor'])->assertForbidden();
    $this->patch("/logins/{$target->id}/switch-off", ['reason' => 'x'])->assertForbidden();
    $this->patch("/logins/{$target->id}/switch-on")->assertForbidden();
})->with([AccessLevel::Bookkeeper, AccessLevel::Neighbour]);

it('logs out a switched-off or withdrawn user on their next request', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();
    $user->forceFill(['active' => false])->save();
    $this->get('/')->assertRedirect('/login');

    $other = User::factory()->create();
    $this->actingAs($other)->get('/')->assertOk();
    $other->withdraw('Left the neighbourhood');
    $this->get('/')->assertRedirect('/login');
});
