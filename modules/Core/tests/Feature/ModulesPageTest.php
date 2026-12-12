<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ModuleSwitch;
use Modules\Core\Modules\ModuleRegistry;

uses(RefreshDatabase::class);

function as_level(AccessLevel $level): Contact
{
    $contact = Contact::factory()->level($level)->create();
    test()->actingAs($contact);

    return $contact;
}

it('shows the Treasurer Core and Register as always on and work hours with a switch', function () {
    as_level(AccessLevel::Treasurer);

    $this->get('/modules')->assertOk()
        ->assertSee('Core')->assertSee('Register')->assertSee('always on')
        ->assertSee('Work hours')
        ->assertSee('Switch work hours off');
});

it('shows the Bookkeeper and Auditor the page without a switch', function (AccessLevel $level) {
    as_level($level);

    $this->get('/modules')->assertOk()->assertSee('Work hours')->assertDontSee('Switch work hours off');
})->with([AccessLevel::Bookkeeper, AccessLevel::Auditor]);

it('gives a neighbour 403', function () {
    as_level(AccessLevel::Neighbour);

    $this->get('/modules')->assertForbidden();
});

it('switches work hours off with a note and the history shows it', function () {
    $treasurer = as_level(AccessLevel::Treasurer);

    $this->post('/modules/workhours/switch', ['state' => 'off', 'note' => 'GM 3 March 2027'])
        ->assertRedirect('/modules')->assertSessionHas('status');

    expect(app(ModuleRegistry::class)->isOn('workhours'))->toBeFalse();
    $row = ModuleSwitch::query()->latest('id')->first();
    expect($row->state)->toBe('off')->and($row->created_by)->toBe($treasurer->id);

    $this->get('/modules')->assertOk()
        ->assertSee('GM 3 March 2027')->assertSee($treasurer->name)->assertSee('Off')
        ->assertSee('Switch work hours on');
});

it('refuses a blank note or one over 200 characters', function (string $note) {
    as_level(AccessLevel::Treasurer);

    $this->from('/modules')->post('/modules/workhours/switch', ['state' => 'off', 'note' => $note])
        ->assertRedirect('/modules')->assertSessionHasErrors('note');

    expect(ModuleSwitch::count())->toBe(0);
})->with(['blank' => '', 'spaces' => '   ', 'long' => str_repeat('x', 201)]);

it('refuses a state that is not on or off', function () {
    as_level(AccessLevel::Treasurer);

    $this->from('/modules')->post('/modules/workhours/switch', ['state' => 'maybe', 'note' => 'x'])
        ->assertSessionHasErrors('state');
});

it('does not let the Secretary switch', function () {
    as_level(AccessLevel::Secretary);

    $this->post('/modules/workhours/switch', ['state' => 'off', 'note' => 'x'])->assertForbidden();
    expect(ModuleSwitch::count())->toBe(0);
});

it('answers 404 for an unknown module key', function () {
    as_level(AccessLevel::Treasurer);

    $this->post('/modules/nothing/switch', ['state' => 'off', 'note' => 'x'])->assertNotFound();
});

it("lists the module's owns items inside the switch-off fold", function () {
    as_level(AccessLevel::Treasurer);
    $owns = app(ModuleRegistry::class)->all()['workhours']->owns;

    $html = $this->get('/modules')->assertOk()->getContent();

    expect($owns)->not->toBeEmpty();
    expect(preg_match('/<details[^>]*data-switch-off[^>]*>(.*?)<\/details>/s', $html, $m))->toBe(1);
    expect($m[1])->toContain('Switch work hours off');
    foreach ($owns as $item) {
        expect($m[1])->toContain(e($item));
    }
});
