<?php

it('renders the home page with htmx wired up', function () {
    $this->get('/')->assertOk()
        ->assertSee('hx-get="/partials/server-time"', false)
        ->assertSee('name="csrf-token"', false);
});

it('returns only the fragment for an htmx request', function () {
    $this->get('/partials/server-time', ['HX-Request' => 'true'])
        ->assertOk()
        ->assertDontSee('<html', false);
});
