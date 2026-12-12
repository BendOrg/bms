<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\ModuleSwitch;

uses(RefreshDatabase::class);

function menu_page(AccessLevel $level)
{
    return test()->actingAs(Contact::factory()->level($level)->create())->get('/me')->assertOk();
}

function block_an_address(): void
{
    IpBlock::query()->create(['ip_address' => '203.0.113.9', 'failures' => 10, 'blocked_until' => now()->addDay()]);
}

it('shows a treasurer Admin with policies, audit trail, modules and blocked addresses', function () {
    menu_page(AccessLevel::Treasurer)
        ->assertSee('Admin')
        ->assertSee('href="/policies"', false)
        ->assertSee('href="/audit"', false)
        ->assertSee('href="/modules"', false)
        ->assertSee('href="/ip-blocks"', false)
        ->assertSee('Blocked addresses');
});

it('shows a neighbour no Admin fold-out at all', function () {
    menu_page(AccessLevel::Neighbour)
        ->assertDontSee('Admin')
        ->assertDontSee('href="/policies"', false)
        ->assertDontSee('href="/ip-blocks"', false);
});

it('shows the Secretary Admin with Policies and Blocked addresses, and the count only when a block exists', function () {
    $html = menu_page(AccessLevel::Secretary)->assertSee('Admin')
        ->assertSee('href="/ip-blocks"', false)
        ->assertSee('href="/policies"', false)
        ->assertDontSee('href="/audit"', false)
        ->assertDontSee('href="/modules"', false)
        ->assertDontSee('Blocked addresses (')
        ->getContent();
    expect($html)->toContain('Blocked addresses');

    block_an_address();
    menu_page(AccessLevel::Secretary)->assertSee('Blocked addresses (1)');
});

it('lists in the Work hours fold-out only the pages the person may open', function () {
    $neighbour = menu_page(AccessLevel::Neighbour)->assertSee('Work hours')->assertSee('My hours')
        ->assertDontSee('href="/work-hours/periods"', false)
        ->assertDontSee('href="/work-hours/paper"', false);
    expect($neighbour->getContent())->toContain('<summary');

    menu_page(AccessLevel::Treasurer)
        ->assertSee('href="/work-hours/periods"', false)
        ->assertSee('href="/work-hours/reports"', false);
});

it('drops the Work hours fold-out while the module is off', function () {
    ModuleSwitch::query()->forceCreate(['module' => 'workhours', 'state' => 'off', 'note' => 'test', 'created_at' => now(), 'updated_at' => now()]);

    menu_page(AccessLevel::Treasurer)
        ->assertDontSee('My hours')
        ->assertDontSee('href="/work-hours/periods"', false)
        ->assertSee('href="/policies"', false);
});

it('shows a count badge on the Admin label while a block is in force, and none otherwise', function () {
    menu_page(AccessLevel::Secretary)->assertDontSee('blocked address');

    block_an_address();
    menu_page(AccessLevel::Secretary)->assertSee('1 blocked address', false);
});
