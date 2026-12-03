<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the home page with htmx wired up', function () {
    $this->actingAs(User::factory()->create()->fresh())->get('/')->assertOk()
        ->assertSee('hx-get="/partials/server-time"', false)
        ->assertSee('name="csrf-token"', false);
});

it('returns only the fragment for an htmx request', function () {
    $this->actingAs(User::factory()->create()->fresh())->get('/partials/server-time', ['HX-Request' => 'true'])
        ->assertOk()
        ->assertDontSee('<html', false);
});
