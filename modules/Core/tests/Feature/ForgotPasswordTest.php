<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Mail\PasswordLink;

uses(RefreshDatabase::class);

it('renders the forgot mail with its link and 24 hours', function () {
    $html = (new PasswordLink('Ann Lee', 'https://bms.example.org/password/set/abc', 24))->render();

    expect($html)->toContain('https://bms.example.org/password/set/abc')
        ->toContain('24 hours')
        ->toContain('Forgot your password?')
        ->not->toContain('system admin');
});
