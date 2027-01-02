<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\AccessGroupController;
use Modules\Core\Http\Controllers\AccessGroupMemberController;
use Modules\Core\Http\Controllers\AdminLoginEmailController;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Http\Controllers\CalendarController;
use Modules\Core\Http\Controllers\ForgotPasswordController;
use Modules\Core\Http\Controllers\IpBlockController;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\LoginEmailController;
use Modules\Core\Http\Controllers\ModulesController;
use Modules\Core\Http\Controllers\PoliciesController;
use Modules\Core\Http\Controllers\PolicyVersionsController;
use Modules\Core\Http\Controllers\RemovalController;
use Modules\Core\Http\Controllers\SetPasswordController;
use Modules\Core\Http\Controllers\StyleguideController;
use Modules\Core\Http\Controllers\TwoStepChallengeController;
use Modules\Core\Http\Controllers\TwoStepSetupController;
use Modules\Core\Http\Controllers\ViewAsController;
use Modules\Core\Http\Middleware\RefuseBlockedIp;

Route::middleware(RefuseBlockedIp::class)->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('core.login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login')->name('core.login.attempt');
    Route::get('/login/two-step', [TwoStepChallengeController::class, 'show'])->name('core.login.two-step');
    Route::post('/login/two-step', [TwoStepChallengeController::class, 'verify'])->middleware('throttle:login')->name('core.login.two-step.verify');
    Route::get('/password/set/{token}', [SetPasswordController::class, 'show'])->name('core.password.set');
    Route::post('/password/set', [SetPasswordController::class, 'store'])->middleware('throttle:login')->name('core.password.store');
    Route::get('/password/forgot', [ForgotPasswordController::class, 'show'])->middleware('guest')->name('core.password.forgot');
    Route::post('/password/forgot', [ForgotPasswordController::class, 'store'])->middleware(['guest', 'throttle:login'])->name('core.password.forgot.send');
    // The link of a system admin's request to move a log-in email: no log-in needed, the password is (#316).
    Route::get('/login-email/{token}', [AdminLoginEmailController::class, 'show'])->where('token', '[A-Za-z0-9]{64}')->name('core.login-email.confirm-form');
    Route::post('/login-email/{token}', [AdminLoginEmailController::class, 'confirm'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:login')->name('core.login-email.confirm');
});
Route::post('/logout', [LoginController::class, 'logout'])->name('core.logout');

Route::middleware('auth')->group(function () {
    Route::get('/policies', [PoliciesController::class, 'index'])->name('core.policies.index');
    Route::post('/policies', [PoliciesController::class, 'store'])->name('core.policies.store');
    Route::get('/policies/{key}', [PoliciesController::class, 'show'])->name('core.policies.show');
    Route::patch('/policies/{key}', [PoliciesController::class, 'update'])->name('core.policies.update');
    Route::post('/policies/{key}/drafts', [PolicyVersionsController::class, 'draft'])->name('core.policies.drafts.store');
    Route::get('/policies/{key}/versions/{number}', [PolicyVersionsController::class, 'show'])->whereNumber('number')->name('core.policies.versions.show');
    Route::post('/policies/{key}/versions/{number}/accept', [PolicyVersionsController::class, 'accept'])->whereNumber('number')->name('core.policies.versions.accept');
    Route::post('/policies/{key}/versions/{number}/reject', [PolicyVersionsController::class, 'reject'])->whereNumber('number')->name('core.policies.versions.reject');
    Route::post('/policies/{key}/versions/{number}/withdraw', [PolicyVersionsController::class, 'withdraw'])->whereNumber('number')->name('core.policies.versions.withdraw');
    Route::get('/policies/{key}/versions/{number}/file', [PolicyVersionsController::class, 'file'])->whereNumber('number')->name('core.policies.versions.file');

    Route::get('/calendar', CalendarController::class)->name('core.calendar');

    Route::get('/modules', [ModulesController::class, 'index'])->name('core.modules.index');
    // Every shared component on one page, for the people who build BMS (#145); never on production.
    if (! app()->isProduction()) {
        Route::get('/styleguide', StyleguideController::class)->name('core.styleguide');
    }
    Route::post('/modules/{key}/switch', [ModulesController::class, 'switch'])->name('core.modules.switch');

    Route::get('/audit', [AuditTrailController::class, 'index'])->name('core.audit.index');
    Route::get('/audit.csv', [AuditTrailController::class, 'csv'])->name('core.audit.csv');

    Route::get('/access-groups', [AccessGroupController::class, 'index'])->name('core.access-groups.index');
    Route::post('/access-groups', [AccessGroupController::class, 'store'])->name('core.access-groups.store');
    Route::get('/access-groups/{group}', [AccessGroupController::class, 'show'])->name('core.access-groups.show');
    Route::patch('/access-groups/{group}', [AccessGroupController::class, 'update'])->name('core.access-groups.update');
    Route::post('/access-groups/{group}/withdraw', [AccessGroupController::class, 'withdraw'])->name('core.access-groups.withdraw');
    Route::post('/access-groups/{group}/tick', [AccessGroupController::class, 'tick'])->name('core.access-groups.tick');
    Route::post('/access-groups/{group}/untick', [AccessGroupController::class, 'untick'])->name('core.access-groups.untick');
    Route::post('/access-groups/{group}/members', [AccessGroupMemberController::class, 'add'])->name('core.access-groups.members.add');
    Route::post('/access-groups/{group}/members/remove', [AccessGroupMemberController::class, 'remove'])->name('core.access-groups.members.remove');

    Route::get('/ip-blocks', [IpBlockController::class, 'index'])->name('core.ip-blocks.index');
    Route::post('/ip-blocks/{block}/lift', [IpBlockController::class, 'lift'])->whereNumber('block')->name('core.ip-blocks.lift');

    Route::get('/me/email', [LoginEmailController::class, 'show'])->name('core.me.email');
    Route::post('/me/email', [LoginEmailController::class, 'store'])->middleware('throttle:login')->name('core.me.email.store');
    Route::get('/me/email/{token}', [LoginEmailController::class, 'confirmShow'])->where('token', '[A-Za-z0-9]{64}')->name('core.me.email.confirm-form');
    Route::post('/me/email/{token}', [LoginEmailController::class, 'confirm'])->where('token', '[A-Za-z0-9]{64}')->name('core.me.email.confirm');

    Route::post('/me/view-as', [ViewAsController::class, 'start'])->name('core.me.view-as');
    Route::post('/me/view-as/stop', [ViewAsController::class, 'stop'])->name('core.me.view-as.stop');

    Route::get('/me/two-step', [TwoStepSetupController::class, 'show'])->name('core.me.two-step');
    Route::post('/me/two-step', [TwoStepSetupController::class, 'store'])->middleware('throttle:login')->name('core.me.two-step.store');
    Route::get('/me/two-step/codes', [TwoStepSetupController::class, 'codes'])->name('core.me.two-step.codes');
    Route::post('/me/two-step/codes', [TwoStepSetupController::class, 'renew'])->middleware('throttle:login')->name('core.me.two-step.renew');

    Route::get('/removals', [RemovalController::class, 'index'])->name('core.removals.index');
    Route::post('/me/removal', [RemovalController::class, 'askSelf'])->name('core.removals.ask-self');
    Route::post('/contacts/{contact}/removal', [RemovalController::class, 'askFor'])->whereNumber('contact')->name('core.removals.ask-for');
    Route::post('/removals/{removal}/prepare', [RemovalController::class, 'prepare'])->whereNumber('removal')->name('core.removals.prepare');
    Route::post('/removals/{removal}/confirm', [RemovalController::class, 'confirm'])->whereNumber('removal')->name('core.removals.confirm');
    Route::post('/removals/{removal}/bills-settled', [RemovalController::class, 'billsSettled'])->whereNumber('removal')->name('core.removals.bills-settled');
    Route::post('/removals/{removal}/withdraw', [RemovalController::class, 'withdraw'])->whereNumber('removal')->name('core.removals.withdraw');
});
