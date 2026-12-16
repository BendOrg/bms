<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AccessGroupController;
use Modules\Core\Http\Controllers\AccessGroupMemberController;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Http\Controllers\ForgotPasswordController;
use Modules\Core\Http\Controllers\IpBlockController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\LoginEmailController;
use Modules\Core\Http\Controllers\ModulesController;
use Modules\Core\Http\Controllers\PoliciesController;
use Modules\Core\Http\Controllers\PolicyVersionsController;
use Modules\Core\Http\Controllers\RemovalController;
use Modules\Core\Http\Controllers\SetPasswordController;
use Modules\Core\Http\Controllers\TwoStepChallengeController;
use Modules\Core\Http\Controllers\TwoStepSetupController;
use Modules\Core\Http\Middleware\RefuseBlockedIp;

Route::middleware(RefuseBlockedIp::class)->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
    Route::get('/login/two-step', [TwoStepChallengeController::class, 'show']);
    Route::post('/login/two-step', [TwoStepChallengeController::class, 'verify'])->middleware('throttle:login');
    Route::get('/password/set/{token}', [SetPasswordController::class, 'show'])->name('password.set');
    Route::post('/password/set', [SetPasswordController::class, 'store'])->middleware('throttle:login');
    Route::get('/password/forgot', [ForgotPasswordController::class, 'show'])->middleware('guest')->name('password.forgot');
    Route::post('/password/forgot', [ForgotPasswordController::class, 'store'])->middleware(['guest', 'throttle:login']);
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

    Route::get('/access-groups', [AccessGroupController::class, 'index'])->name('access-groups.index');
    Route::post('/access-groups', [AccessGroupController::class, 'store'])->name('access-groups.store');
    Route::get('/access-groups/{group}', [AccessGroupController::class, 'show'])->name('access-groups.show');
    Route::patch('/access-groups/{group}', [AccessGroupController::class, 'update'])->name('access-groups.update');
    Route::post('/access-groups/{group}/withdraw', [AccessGroupController::class, 'withdraw'])->name('access-groups.withdraw');
    Route::post('/access-groups/{group}/tick', [AccessGroupController::class, 'tick'])->name('access-groups.tick');
    Route::post('/access-groups/{group}/untick', [AccessGroupController::class, 'untick'])->name('access-groups.untick');
    Route::post('/access-groups/{group}/members', [AccessGroupMemberController::class, 'add'])->name('access-groups.members.add');
    Route::post('/access-groups/{group}/members/remove', [AccessGroupMemberController::class, 'remove'])->name('access-groups.members.remove');

    Route::get('/ip-blocks', [IpBlockController::class, 'index']);
    Route::post('/ip-blocks/{block}/lift', [IpBlockController::class, 'lift'])->whereNumber('block');

    Route::get('/me/email', [LoginEmailController::class, 'show']);
    Route::post('/me/email', [LoginEmailController::class, 'store'])->middleware('throttle:login');
    Route::get('/me/email/{token}', [LoginEmailController::class, 'confirmShow'])->where('token', '[A-Za-z0-9]{64}');
    Route::post('/me/email/{token}', [LoginEmailController::class, 'confirm'])->where('token', '[A-Za-z0-9]{64}');

    Route::get('/me/two-step', [TwoStepSetupController::class, 'show']);
    Route::post('/me/two-step', [TwoStepSetupController::class, 'store'])->middleware('throttle:login');
    Route::get('/me/two-step/codes', [TwoStepSetupController::class, 'codes']);
    Route::post('/me/two-step/codes', [TwoStepSetupController::class, 'renew'])->middleware('throttle:login');

    Route::get('/removals', [RemovalController::class, 'index']);
    Route::post('/me/removal', [RemovalController::class, 'askSelf']);
    Route::post('/contacts/{contact}/removal', [RemovalController::class, 'askFor'])->whereNumber('contact')->name('removals.ask-for');
    Route::post('/removals/{removal}/prepare', [RemovalController::class, 'prepare'])->whereNumber('removal');
    Route::post('/removals/{removal}/confirm', [RemovalController::class, 'confirm'])->whereNumber('removal');
    Route::post('/removals/{removal}/bills-settled', [RemovalController::class, 'billsSettled'])->whereNumber('removal');
    Route::post('/removals/{removal}/withdraw', [RemovalController::class, 'withdraw'])->whereNumber('removal');
});
