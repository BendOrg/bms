<?php

use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleDefinition;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Pages\PageSlots;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\CurrencyChoice;

function rwwhoOffLot(): array
{
    test()->actingAs(Contact::factory()->inGroup('finance-team')->create());
    $lot = Lot::factory()->create();
    $owner = LotOwner::factory()->create([
        'lot_id' => $lot->id, 'owned_from' => '2020-01-01', 'receives_invoice' => true,
        'contact_id' => Contact::factory()->create()->id,
    ]);
    $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '7', 'does_work_hours' => true]);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => Contact::factory()->create()->id, 'role' => 'tenant', 'moved_in' => '2024-01-01', 'moved_out' => null]);

    return [$lot, $owner, $household];
}

function rwwhoWorkHoursOff(): void
{
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    expect(PolicyVersion::query()->count())->toBe(0);
}

it('the lot page renders without currency, work-hours badge or tick', function () {
    [$lot, $owner] = rwwhoOffLot();
    CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'effective_from' => '2024-01-01']);
    rwwhoWorkHoursOff();

    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()
        ->assertDontSee('Work hours paid in')
        ->assertDontSee('Work hours currency')
        ->assertDontSee('Record a currency choice')
        ->assertDontSee('Currency history')
        ->assertDontSee('does work hours')
        ->assertDontSee('does_work_hours', false)
        ->assertDontSee('Does work hours')
        ->assertDontSee('no work hours');
});

it('the household form has no does-work-hours tick and saving keeps the stored value', function () {
    [, , $household] = rwwhoOffLot();
    rwwhoWorkHoursOff();

    $this->get("/register/households/{$household->id}/edit")->assertOk()->assertDontSee('does_work_hours', false);

    $this->patch("/register/households/{$household->id}/edit", ['label' => '7b', 'pays_electricity' => '1', 'does_work_hours' => '0'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $fresh = Household::current()->where('label', '7b')->sole();
    expect($fresh->does_work_hours)->toBeTrue();
});

it('the move-in form renders without role help', function () {
    [, , $household] = rwwhoOffLot();
    rwwhoWorkHoursOff();

    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertDontSee('responsible for work hours')
        ->assertDontSee('wh.roles_owing');
});

it('recording a currency choice answers 404', function () {
    [, $owner] = rwwhoOffLot();
    rwwhoWorkHoursOff();

    $this->post("/register/lot-owners/{$owner->id}/currency", ['currency' => 'dollars', 'effective_from' => '2027-01-01'])->assertNotFound();
    expect(CurrencyChoice::query()->count())->toBe(0);
});

it('withdrawing a currency choice answers 404', function () {
    [, $owner] = rwwhoOffLot();
    $choice = CurrencyChoice::factory()->create(['lot_owner_id' => $owner->id, 'effective_from' => '2024-01-01']);
    rwwhoWorkHoursOff();

    $this->post("/register/currency-choices/{$choice->id}/withdraw", ['reason' => 'Mistake'])->assertNotFound();
    expect(CurrencyChoice::current()->count())->toBe(1);
});

it('the lot page still shows the currency line while work hours is on', function () {
    [$lot] = rwwhoOffLot();

    $this->followingRedirects()->get("/register/lots/{$lot->id}")->assertOk()->assertSee('Work hours currency not recorded');
});

it('My details shows no work-hours notice or wording while off', function () {
    [, , $household] = rwwhoOffLot();
    $me = Contact::factory()->inGroup('residents')->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $me->id, 'role' => 'tenant', 'moved_in' => '2024-01-01', 'moved_out' => null]);
    $this->actingAs($me);
    rwwhoWorkHoursOff();

    $this->get('/me')->assertOk()
        ->assertSee('You live here.')
        ->assertDontSee('Work-hours roles')
        ->assertDontSee('owes work hours')
        ->assertDontSee('owe work hours');
});

it('asks the modules again for the role help on the move-in form, and answers while work hours is off (#130)', function () {
    [, , $household] = rwwhoOffLot();
    rwwhoWorkHoursOff();
    app(ModuleRegistry::class)->define(new ModuleDefinition('madeup', 'Made-up module', 'For tests.', []));
    app(PageSlots::class)->add('register.move-in.role', 'madeup', 'workhours::register.role-help',
        fn (array $c) => ['text' => "made-up help for {$c['role']} on {$c['movedIn']->toDateString()}"]);

    $this->get("/register/households/{$household->id}/move-in")->assertOk()
        ->assertSee('hx-get="/register/role-help"', false)->assertSee('made-up help for tenant');
    $this->get('/register/role-help?role=family&moved_in=2026-03-01')->assertOk()
        ->assertSee('id="role-help"', false)->assertSee('made-up help for family on 2026-03-01');
});
