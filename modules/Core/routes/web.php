<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\LoginsController;
use Modules\Core\Http\Controllers\PolicySettingsController;
use Modules\Core\Http\Controllers\PublicHolidaysController;
use Modules\Core\Http\Controllers\SetPasswordController;

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
Route::get('/password/set/{token}', [SetPasswordController::class, 'show'])->name('password.set');
Route::post('/password/set', [SetPasswordController::class, 'store']);

Route::middleware('auth')->group(function () {
    Route::get('/logins', [LoginsController::class, 'index']);
    Route::post('/logins/invite', [LoginsController::class, 'invite']);
    Route::patch('/logins/{user}/level', [LoginsController::class, 'level']);
    Route::patch('/logins/{user}/switch-off', [LoginsController::class, 'switchOff']);
    Route::patch('/logins/{user}/switch-on', [LoginsController::class, 'switchOn']);
    Route::post('/logins/{user}/password-link', [LoginsController::class, 'passwordLink']);

    Route::get('/settings', [PolicySettingsController::class, 'index']);
    Route::post('/settings', [PolicySettingsController::class, 'store']);
    Route::patch('/settings/{setting}/withdraw', [PolicySettingsController::class, 'withdraw']);

    Route::get('/audit', [AuditTrailController::class, 'index']);
    Route::get('/audit.csv', [AuditTrailController::class, 'csv']);

    Route::get('/holidays', [PublicHolidaysController::class, 'index']);
    Route::post('/holidays', [PublicHolidaysController::class, 'store']);
    Route::patch('/holidays/{holiday}/withdraw', [PublicHolidaysController::class, 'withdraw']);
});
