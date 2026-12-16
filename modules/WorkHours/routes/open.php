<?php

use Illuminate\Support\Facades\Route;
use Modules\WorkHours\Http\Controllers\RoleHelpController;

// The work-hours routes that answer while the module is off, loaded behind `web` only (ModuleServiceProvider).
// Answers an empty help while work hours is off, as the register's move-in form may still ask.
Route::get('/register/role-help', RoleHelpController::class)->middleware('auth')->name('wh.role-help');
