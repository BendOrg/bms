<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

it('renders a plain landing page with the htmx and CSRF wiring in the layout', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertOk()
        ->assertSee('Welcome to Bend BMS')
        ->assertDontSee('server time')
        ->assertSee('name="csrf-token"', false);
});

it('offers My details to a resident and Who lives where to an officer', function () {
    $neighbour = Contact::factory()->level(AccessLevel::Neighbour)->create();
    Person::factory()->create(['user_id' => $neighbour->id, 'details_confirmed_at' => now()]);
    $this->actingAs($neighbour)->get('/')->assertSee('href="/me"', false)->assertDontSee('Who lives where');

    $this->actingAs(Contact::factory()->level(AccessLevel::Treasurer)->create())->get('/')->assertSee('Who lives where');
});
