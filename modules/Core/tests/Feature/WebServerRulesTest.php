<?php

use Illuminate\Support\Facades\Route;

/*
 * What public/.htaccess refuses (#440). Apache does not run in the tests, so its rules are read from the file
 * and matched here as Apache matches them: against the path without its first slash.
 */
function refusedByHtaccess(string $path): bool
{
    $text = (string) file_get_contents(base_path('public/.htaccess'));
    preg_match_all('/((?:^\s*RewriteCond .*\n)*)^\s*RewriteRule (\S+) - \[(F(?:,NC)?)\]$/m', $text, $rules, PREG_SET_ORDER);
    expect($rules)->not->toBeEmpty();

    foreach ($rules as [, $conditions, $pattern, $flags]) {
        preg_match_all('/RewriteCond %\{REQUEST_URI\} !(\S+)/', $conditions, $except);
        $excepted = collect($except[1])->contains(fn (string $e) => preg_match("~{$e}~", $path) === 1);
        if (! $excepted && preg_match("~{$pattern}~".(str_contains($flags, 'NC') ? 'i' : ''), ltrim($path, '/')) === 1) {
            return true;
        }
    }

    return false;
}

it('refuses every script but index.php, and hidden files', function (string $path) {
    expect(refusedByHtaccess($path))->toBeTrue();
})->with([
    '/shell.php', '/images/shell.PHP', '/build/index.php', '/shell.php/index.php', '/x.phtml', '/x.phar', '/x.php8',
    '/cgi-bin/x.cgi', '/.env', '/.user.ini', '/.git/config', '/images/.hidden',
]);

it('serves the application, its files and the certificate check', function (string $path) {
    expect(refusedByHtaccess($path))->toBeFalse();
})->with([
    '/index.php', '/', '/login', '/up', '/work-hours/periods', '/release.txt', '/build/assets/app-Bx1.js',
    '/images/bend-logo.jpg', '/.well-known/acme-challenge/abc', '/set-password/ab.phx',
]);

it('has no route that reads or writes the private disk by itself', function () {
    expect(Route::has('storage.local'))->toBeFalse()
        ->and(Route::has('storage.local.upload'))->toBeFalse();
});
