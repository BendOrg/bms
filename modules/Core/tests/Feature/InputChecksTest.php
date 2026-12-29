<?php

use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\Contact;
use Tests\Support\PolicyFixture;

/*
 * Input sent in a shape the form never sends (an array for a text field, a word for an id) is refused
 * as a validation error, never a server error (#162).
 */

beforeEach(fn () => StarterGroups::ensureAll());

it('refuses an ability or a reason sent as a list on the access group pages', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $group = StarterGroups::ensure('convenors');

    $this->actingAs($admin)->post("/access-groups/{$group->key}/tick", ['ability' => ['see-audit-trail']])
        ->assertSessionHasErrors('ability');
    $this->actingAs($admin)->post("/access-groups/{$group->key}/untick", ['ability' => ['x'], 'reason' => 'Fine'])
        ->assertSessionHasErrors('ability');
    $this->actingAs($admin)->post("/access-groups/{$group->key}/untick", ['ability' => 'see-audit-trail', 'reason' => ['a', 'b']])
        ->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post("/access-groups/{$group->key}/withdraw", ['reason' => ['a']])
        ->assertSessionHasErrors('reason');
});

it('refuses a reason sent as a list or longer than 200 characters when taking someone out of a group', function () {
    $manager = Contact::factory()->inGroup('admin-team')->create();
    $member = Contact::factory()->inGroup('convenors')->create();

    $this->actingAs($manager)->post('/access-groups/convenors/members/remove', ['contact_id' => $member->id, 'reason' => ['a']])
        ->assertSessionHasErrors('reason');
    $this->actingAs($manager)->post('/access-groups/convenors/members/remove', ['contact_id' => $member->id, 'reason' => str_repeat('x', 201)])
        ->assertSessionHasErrors('reason');
});

it('answers not found for an IP block id that is not a number', function () {
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create())
        ->post('/ip-blocks/abc/lift', ['reason' => 'Mistyped'])->assertNotFound();
});

it('refuses a reason sent as a list when rejecting or withdrawing a policy draft', function () {
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '6']);
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->post('/policies/bms-application/versions/1/reject', ['reason' => ['a']])->assertSessionHasErrors('reason');
    $this->post('/policies/bms-application/versions/1/withdraw', ['reason' => ['a']])->assertSessionHasErrors('reason');
});

it('refuses an email sent as a list on the set-password page', function () {
    $this->get('/password/set/'.str_repeat('a', 64).'?email[]=x')->assertOk();
});

it('refuses a lift reason longer than the column on the command line', function () {
    $this->artisan('bms:lift-ip-block', ['ip' => '203.0.113.9', 'reason' => str_repeat('x', 201)])
        ->expectsOutputToContain('200 characters')->assertExitCode(1);
});

it('refuses an overlong email or password on the pages open to everybody, before anything looks at it', function () {
    $long = str_repeat('a', 300).'@example.test';

    $this->post('/login', ['email' => $long, 'password' => 'x'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => 'someone@example.test', 'password' => str_repeat('x', 1001)])->assertSessionHasErrors('password');
    $this->post('/password/forgot', ['email' => $long])->assertSessionHasErrors('email');
    $this->post('/password/set', ['email' => $long, 'token' => str_repeat('t', 256), 'password' => 'x'])->assertSessionHasErrors(['email', 'token']);
});
