<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

beforeEach(function () {
    Route::get('/_test/abort/{code}', fn (int $code) => abort($code))->middleware('web');
    Route::get('/_test/refuse', fn () => abort(403, 'Only the Finance Team may do this.'))->middleware('web');
});

it('shows each error on a Bend page with a way back to the start page', function (int $code, string $heading) {
    $response = $this->get("/_test/abort/{$code}")->assertStatus($code);

    $response->assertSee($heading)
        ->assertSee("Error {$code}")
        ->assertSee('href="/"', false)
        ->assertSee('Bend BMS')
        ->assertSee('<a href="#main"', false)
        ->assertDontSee('dark:', false);
})->with([
    [403, 'You may not open this page'],
    [404, 'This page is not here'],
    [419, 'The page was open too long'],
    [429, 'Too many tries'],
    [500, 'Something went wrong'],
    [503, 'BMS is being updated'],
]);

it('shows the reason BMS gives for a refusal', function () {
    $this->get('/_test/refuse')->assertForbidden()->assertSee('Only the Finance Team may do this.');
});

it('shows an unknown address on the Bend page and without the menu', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())
        ->get('/no-such-page')->assertNotFound()
        ->assertSee('This page is not here')
        ->assertDontSee('Log out');
});

it('draws page links in the app look', function () {
    $paginator = new LengthAwarePaginator(range(1, 10), 120, 10, 3, ['path' => '/audit']);

    $html = (string) $paginator->links();

    expect($html)->toContain('aria-label="Pages of results"')
        ->toContain('21 to 30 of 120')
        ->toMatch('/<span aria-current="page"[^>]*><span class="sr-only">Page <\/span>3<\/span>/')
        ->toContain('rel="prev"')->toContain('rel="next"')
        ->not->toContain('dark:')
        ->not->toContain('Pagination Navigation');
});
