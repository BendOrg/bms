<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

// An htmx request whose session has ended gets an empty answer with HX-Redirect, so the browser loads
// the page itself instead of htmx swapping the log-in page into a fragment (#213).

it('sends an htmx request without a log-in to the log-in page by HX-Redirect', function () {
    $response = $this->post('/contacts/1/login', [], ['HX-Request' => 'true'])
        ->assertNoContent()->assertHeaderMissing('Location');
    expect($response->headers->get('HX-Redirect'))->toEndWith('/login');

    // A plain request is redirected as before.
    $this->post('/contacts/1/login')->assertRedirect('/login');
});

it('reloads the page an htmx request came from when its token has expired, and never another site', function () {
    Route::post('/_test/token-expired', fn () => throw new TokenMismatchException('CSRF token mismatch.'))->middleware('web');

    $this->post('/_test/token-expired', [], ['HX-Request' => 'true', 'HX-Current-URL' => 'http://localhost/contacts/5?tab=login'])
        ->assertNoContent()->assertHeader('HX-Redirect', '/contacts/5?tab=login');
    foreach (['https://evil.example/x', '//evil.example/x', '/\\evil.example/x', 'not a url'] as $url) {
        $this->post('/_test/token-expired', [], ['HX-Request' => 'true', 'HX-Current-URL' => $url])
            ->assertNoContent()->assertHeader('HX-Redirect', str_contains($url, '//evil') ? '/x' : '/');
    }
    $this->post('/_test/token-expired', [], ['HX-Request' => 'true'])->assertHeader('HX-Redirect', '/');

    // A plain request still gets the 419 page.
    $this->post('/_test/token-expired')->assertStatus(419);
});

it('logs out a switched-off user on an htmx request by HX-Redirect, with the message waiting', function () {
    $user = Contact::factory()->inGroup('residents')->create(['active' => false]);

    $this->actingAs($user)->get('/me', ['HX-Request' => 'true'])
        ->assertNoContent()->assertHeader('HX-Redirect', '/login')
        ->assertSessionHasErrors(['email' => 'This log-in has been switched off. Please ask a system admin.']);
    $this->assertGuest();
});
