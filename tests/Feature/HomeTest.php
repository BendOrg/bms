<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

it('renders a plain landing page with the htmx and CSRF wiring in the layout', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertOk()
        ->assertSee('Welcome to Bend BMS')
        ->assertDontSee('server time')
        ->assertSee('name="csrf-token"', false);
});

it('offers My details to a resident and Residents to an officer', function () {
    $neighbour = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $this->actingAs($neighbour)->get('/')->assertSee('href="/me"', false)->assertDontSee('>Residents</button>', false);

    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create())->get('/')->assertSee('>Residents</button>', false);
});
