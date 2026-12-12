<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

it('shows a plain page, not a stack trace, when a setting is missing', function () {
    Route::middleware('web')->get('/test-missing-setting', fn () => setting('wh.hours_per_period', '2027-01-01'));

    $this->get('/test-missing-setting')
        ->assertStatus(503)
        ->assertSee('wh.hours_per_period')
        ->assertSee('2027-01-01')
        ->assertSee('Officers enter policy versions under')
        ->assertDontSee('this page will work')
        ->assertDontSee('Stack trace')
        ->assertDontSee('MissingPolicySetting');
});
