<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

it('renders a plain landing page with the htmx and CSRF wiring in the layout', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertOk()
        ->assertSee('Welcome to Bend BMS')
        ->assertDontSee('server time')
        ->assertSee('name="csrf-token"', false);
});

it('offers My details to a resident and Residents to an officer', function () {
    $neighbour = Contact::factory()->inGroup('residents')->create();
    $this->actingAs($neighbour)->get('/')->assertSee('href="/me"', false)->assertDontSee('href="/register" class="inline-flex', false);

    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/')->assertSee('href="/register" class="inline-flex', false);
});

it('shows the thank-you after the welcome step on the landing page', function () {
    $this->actingAs(Contact::factory()->create())->withSession(['status' => "Thank you, that's all done."])->get('/')
        ->assertOk()->assertSee('role="status"', false)->assertSee("Thank you, that's all done.");
});
