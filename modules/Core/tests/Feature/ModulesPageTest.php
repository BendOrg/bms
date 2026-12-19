<?php

use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Models\ModuleSwitch;
use Modules\Core\Modules\ModuleRegistry;

function as_level(string $level): Contact
{
    $contact = Contact::factory()->inGroup($level)->create();
    test()->actingAs($contact);

    return $contact;
}

it('shows the Treasurer Core and Register as always on and work hours with a switch', function () {
    as_level('finance-team');

    $this->get('/modules')->assertOk()
        ->assertSee('Core')->assertSee('Register')->assertSee('always on')
        ->assertSee('Work hours')
        ->assertSee('Switch work hours off');
});

it('shows the Bookkeeper and Auditor the page without a switch', function (string $level) {
    as_level($level);

    $this->get('/modules')->assertOk()->assertSee('Work hours')->assertDontSee('Switch work hours off');
})->with(['bookkeepers', 'auditors']);

it('gives a neighbour 403', function () {
    as_level('residents');

    $this->get('/modules')->assertForbidden();
});

it('switches work hours off with a note and the history shows it', function () {
    $treasurer = as_level('finance-team');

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
    as_level('finance-team');

    $this->from('/modules')->post('/modules/workhours/switch', ['state' => 'off', 'note' => $note])
        ->assertRedirect('/modules')->assertSessionHasErrors('note');

    expect(ModuleSwitch::count())->toBe(0);
})->with(['blank' => '', 'spaces' => '   ', 'long' => str_repeat('x', 201)]);

it('refuses a state that is not on or off', function () {
    as_level('finance-team');

    $this->from('/modules')->post('/modules/workhours/switch', ['state' => 'maybe', 'note' => 'x'])
        ->assertSessionHasErrors('state');
});

it('does not let the Secretary switch', function () {
    as_level('admin-team');

    $this->post('/modules/workhours/switch', ['state' => 'off', 'note' => 'x'])->assertForbidden();
    expect(ModuleSwitch::count())->toBe(0);
});

it('answers 404 for an unknown module key', function () {
    as_level('finance-team');

    $this->post('/modules/nothing/switch', ['state' => 'off', 'note' => 'x'])->assertNotFound();
});

it("lists the module's owns items inside the switch-off pop-up", function () {
    as_level('finance-team');
    $owns = app(ModuleRegistry::class)->all()['workhours']->owns;

    $html = $this->get('/modules')->assertOk()->getContent();

    expect($owns)->not->toBeEmpty();
    expect($html)->toContain('data-dialog-open="switch-off-workhours"');
    expect(preg_match('/<dialog id="switch-off-workhours"[^>]*>(.*?)<\/dialog>/s', $html, $m))->toBe(1);
    expect($m[1])->toContain('Switch work hours off');
    foreach ($owns as $item) {
        expect($m[1])->toContain(e($item));
    }
});

it('shows the switch history fifty to a page (#178)', function () {
    $this->actingAs(Contact::factory()->systemAdmin()->create());
    foreach (range(1, 26) as $i) {
        app(ModuleRegistry::class)->switchTo('workhours', false, "Off {$i}");
        app(ModuleRegistry::class)->switchTo('workhours', true, "On {$i}");
    }

    $this->get('/modules')->assertOk()->assertSee('On 26')->assertDontSee('Off 1<', false)->assertSee('page=2', false);
    $this->get('/modules?page=2')->assertOk()->assertSee('Off 1<', false);
});

it('asks why in a pop-up that a button opens, and opens it again when the note is refused', function () {
    as_level('finance-team');

    $html = $this->get('/modules')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="switch-off-workhours"')
        ->and(Str::before($html, '<dialog id="switch-off-workhours"'))->not->toContain('name="note"')
        ->and(Str::after($html, '<dialog id="switch-off-workhours"'))->toContain('name="note"');

    $this->followingRedirects()->from('/modules')->post('/modules/workhours/switch', ['state' => 'off', 'note' => '', 'module' => 'workhours', 'dialog' => 'switch-off-workhours'])
        ->assertOk()->assertSee('<dialog id="switch-off-workhours" data-open-on-load', false);
});
