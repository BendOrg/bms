<?php

use Illuminate\Support\Facades\Queue;

// The log-in and password pages have their own layout, which must show a redirect's message as the main one
// does (#432). These read the page after the redirect, not the session.

it('says on the page that a password link was asked for', function () {
    Queue::fake();

    $this->followingRedirects()->from('/password/forgot')->post('/password/forgot', ['email' => 'nobody@example.test'])
        ->assertOk()
        ->assertSee('Send me a link')
        ->assertSee('If this email has a BMS log-in, we have sent it a link to choose a new password.');
});

it('shows the status and the warning of a redirect on the log-in page', function () {
    $this->withSession(['status' => 'Your password is set. You can log in now.', 'warning' => 'A made-up warning.'])
        ->get('/login')->assertOk()
        ->assertSee('Your password is set. You can log in now.')->assertSee('A made-up warning.');
});

it('shows a form error once, beside its field', function () {
    $page = $this->followingRedirects()->from('/password/forgot')->post('/password/forgot', ['email' => 'not an email'])->assertOk();

    expect(substr_count($page->getContent(), 'must be a valid email address'))->toBe(1);
});
