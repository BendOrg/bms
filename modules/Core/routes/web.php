<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Http\Controllers\IpBlockController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\ModulesController;
use Modules\Core\Http\Controllers\PoliciesController;
use Modules\Core\Http\Controllers\PolicyVersionsController;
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
    Route::get('/policies', [PoliciesController::class, 'index']);
    Route::post('/policies', [PoliciesController::class, 'store']);
    Route::get('/policies/{key}', [PoliciesController::class, 'show']);
    Route::patch('/policies/{key}', [PoliciesController::class, 'update']);
    Route::post('/policies/{key}/drafts', [PolicyVersionsController::class, 'draft']);
    Route::get('/policies/{key}/versions/{number}', [PolicyVersionsController::class, 'show'])->whereNumber('number');
    Route::post('/policies/{key}/versions/{number}/accept', [PolicyVersionsController::class, 'accept'])->whereNumber('number');
    Route::post('/policies/{key}/versions/{number}/reject', [PolicyVersionsController::class, 'reject'])->whereNumber('number');
    Route::post('/policies/{key}/versions/{number}/withdraw', [PolicyVersionsController::class, 'withdraw'])->whereNumber('number');
    Route::get('/policies/{key}/versions/{number}/file', [PolicyVersionsController::class, 'file'])->whereNumber('number');

    Route::get('/modules', [ModulesController::class, 'index']);
    Route::post('/modules/{key}/switch', [ModulesController::class, 'switch']);

    Route::get('/audit', [AuditTrailController::class, 'index']);
    Route::get('/audit.csv', [AuditTrailController::class, 'csv']);

    Route::get('/ip-blocks', [IpBlockController::class, 'index']);
    Route::post('/ip-blocks/{block}/lift', [IpBlockController::class, 'lift']);
});
