<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Http\Controllers\ForgotPasswordController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Security\IpGuard;

uses(RefreshDatabase::class);

/** #160: every bms.* limit stops with a clear message when it is missing, never becoming 0. */
it('stops with a clear message when a limit is missing', function (string $key, Closure $use) {
    config(["bms.{$key}" => null]);

    expect($use)->toThrow(RuntimeException::class, "Config bms.{$key} is missing.");
})->with([
    'ip_block_failures' => ['ip_block_failures', fn () => app(IpGuard::class)->recordFailure('203.0.113.80')],
    'ip_block_window_minutes' => ['ip_block_window_minutes', fn () => app(IpGuard::class)->recordFailure('203.0.113.80')],
    'password_link_hours' => ['password_link_hours', fn () => ForgotPasswordController::answer()],
    'password_min_length' => ['password_min_length', fn () => test()->withoutExceptionHandling()->post('/password/set', ['token' => 'x', 'email' => 'a@example.test', 'password' => 'p', 'password_confirmation' => 'p'])],
]);

it('counts a failed log-in even when the address lock does not come free', function () {
    // Another request holds the lock for longer than a failure waits for it (5 seconds).
    expect(Cache::lock('ip-guard|127.0.0.1', 10)->get())->toBeTrue();

    $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertSessionHasErrors(['email' => LoginController::FAILED]);
    expect(Cache::get('ip-failures|127.0.0.1'))->toHaveCount(1);
});
