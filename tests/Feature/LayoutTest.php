<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Modules\Core\Access\AccessLevel;

uses(RefreshDatabase::class);

it('shows the Log-ins menu link only to treasurer and secretary', function (AccessLevel $level, bool $sees) {
    $response = $this->actingAs(User::factory()->level($level)->create())->get('/')->assertOk();

    $sees ? $response->assertSee('href="/logins"', false) : $response->assertDontSee('href="/logins"', false);
})->with([
    'treasurer' => [AccessLevel::Treasurer, true],
    'secretary' => [AccessLevel::Secretary, true],
    'auditor' => [AccessLevel::Auditor, false],
    'bookkeeper' => [AccessLevel::Bookkeeper, false],
]);

it('marks the current page link in the menu', function () {
    $user = User::factory()->level(AccessLevel::Treasurer)->create();

    $html = $this->actingAs($user)->get('/logins')->assertOk()->getContent();

    expect($html)->toMatch('/<a href="\/logins"[^>]*data-current="true"/')
        ->and($html)->not->toMatch('/<a href="\/audit"[^>]*data-current="true"/');
});

it('shows the audit trail line in the footer', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertSee('Every change is kept in the audit trail');
});

it('shows the test-site line only on staging', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/')->assertDontSee('Test site with made-up data');

    $this->app['env'] = 'staging';
    $this->actingAs($user)->get('/')->assertSee('Test site with made-up data');
});

it('renders the button, tile and table components', function () {
    $html = Blade::render(<<<'BLADE'
        <x-button variant="secondary">Save it</x-button>
        <x-tile tone="teal" href="/x" label="Residents">12</x-tile>
        <x-table><thead><tr><th>A</th></tr></thead><tbody><tr><td>b</td></tr></tbody></x-table>
        <x-card tone="amber">Card body</x-card>
        <x-badge kind="signed">Signed</x-badge>
        <x-flash>Saved</x-flash>
        <x-page-heading>Title</x-page-heading>
        <x-section-heading tone="leaf">Part</x-section-heading>
    BLADE);

    expect($html)->toContain('Save it')->toContain('Residents')->toContain('>12<')
        ->toContain('<table')->toContain('Card body')->toContain('Signed')->toContain('Saved')->toContain('Title')->toContain('Part');
});
