<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\ModuleSwitch;

uses(RefreshDatabase::class);

function menu_page(string $level)
{
    return test()->actingAs(Contact::factory()->inGroup($level)->create())->get('/me')->assertOk();
}

function block_an_address(): void
{
    IpBlock::query()->forceCreate(['ip_address' => '203.0.113.9', 'failures' => 10, 'blocked_until' => now()->addDay()]);
}

it('shows a treasurer Admin with policies, audit trail, modules and blocked addresses', function () {
    menu_page('finance-team')
        ->assertSee('>Admin <span aria-hidden="true">', false)
        ->assertSee('href="/policies"', false)
        ->assertSee('href="/audit"', false)
        ->assertSee('href="/modules"', false)
        ->assertSee('href="/ip-blocks"', false)
        ->assertSee('Blocked addresses');
});

it('shows a neighbour no Admin fold-out at all', function () {
    // The fold-out's own label; the page text may name the Admin Team.
    menu_page('residents')
        ->assertDontSee('>Admin <span aria-hidden="true">', false)
        ->assertDontSee('href="/policies"', false)
        ->assertDontSee('href="/ip-blocks"', false);
});

it('shows the Secretary Admin with Policies and Blocked addresses, and the count only when a block exists', function () {
    $html = menu_page('admin-team')->assertSee('Admin')
        ->assertSee('href="/ip-blocks"', false)
        ->assertSee('href="/policies"', false)
        ->assertDontSee('href="/audit"', false)
        ->assertDontSee('href="/modules"', false)
        ->assertDontSee('Blocked addresses (')
        ->getContent();
    expect($html)->toContain('Blocked addresses');

    block_an_address();
    menu_page('admin-team')->assertSee('Blocked addresses (1)');
});

it('lists in the Work hours fold-out only the pages the person may open', function () {
    $neighbour = menu_page('residents')->assertSee('Work hours')->assertSee('My hours')
        ->assertDontSee('href="/work-hours/periods"', false)
        ->assertDontSee('href="/work-hours/paper"', false);
    expect($neighbour->getContent())->toContain('<summary');

    menu_page('finance-team')
        ->assertSee('href="/work-hours/periods"', false)
        ->assertSee('href="/work-hours/reports"', false);
});

it('drops the Work hours fold-out while the module is off', function () {
    ModuleSwitch::query()->forceCreate(['module' => 'workhours', 'state' => 'off', 'note' => 'test', 'created_at' => now(), 'updated_at' => now()]);

    menu_page('finance-team')
        ->assertDontSee('My hours')
        ->assertDontSee('href="/work-hours/periods"', false)
        ->assertSee('href="/policies"', false);
});

it('shows a count badge on the Admin label while a block is in force, and none otherwise', function () {
    menu_page('admin-team')->assertDontSee('blocked address');

    block_an_address();
    menu_page('admin-team')->assertSee('1 blocked address', false);
});
