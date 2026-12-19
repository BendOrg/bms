<?php

use Modules\Core\Models\Contact;

it('renders the home page with the htmx and CSRF wiring in the layout', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertOk()
        ->assertSee('Good ', false)
        ->assertDontSee('server time')
        ->assertSee('name="csrf-token"', false);
});

it('shows the thank-you after the welcome step on the landing page', function () {
    $this->actingAs(Contact::factory()->create())->withSession(['status' => "Thank you, that's all done."])->get('/')
        ->assertOk()->assertSee('role="status"', false)->assertSee("Thank you, that's all done.");
});
