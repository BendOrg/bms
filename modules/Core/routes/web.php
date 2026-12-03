<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\LoginController;
use Modules\Core\Http\Controllers\SetPasswordController;

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
Route::get('/password/set/{token}', [SetPasswordController::class, 'show'])->name('password.set');
Route::post('/password/set', [SetPasswordController::class, 'store']);
