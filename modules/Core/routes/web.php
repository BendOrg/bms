<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Http\Controllers\IpBlockController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\ModulesController;
use Modules\Core\Http\Controllers\PolicySettingsController;
use Modules\Core\Http\Controllers\SetPasswordController;
use Modules\Core\Http\Middleware\RefuseBlockedIp;

Route::middleware(RefuseBlockedIp::class)->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::get('/password/set/{token}', [SetPasswordController::class, 'show'])->name('password.set');
    Route::post('/password/set', [SetPasswordController::class, 'store'])->middleware('throttle:login');
});
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

Route::middleware('auth')->group(function () {
    Route::get('/settings', [PolicySettingsController::class, 'index']);
    Route::post('/settings', [PolicySettingsController::class, 'store']);
    Route::patch('/settings/{setting}/withdraw', [PolicySettingsController::class, 'withdraw']);

    Route::get('/modules', [ModulesController::class, 'index']);
    Route::post('/modules/{key}/switch', [ModulesController::class, 'switch']);

    Route::get('/audit', [AuditTrailController::class, 'index']);
    Route::get('/audit.csv', [AuditTrailController::class, 'csv']);

    Route::get('/ip-blocks', [IpBlockController::class, 'index']);
    Route::post('/ip-blocks/{block}/lift', [IpBlockController::class, 'lift']);
});
