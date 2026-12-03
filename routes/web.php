<?php

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Middleware\EnsureActive;

Route::middleware(['auth', EnsureActive::class])->group(function () {
    Route::view('/', 'home');

    Route::get('/partials/server-time', fn () => view('partials.server-time'));
});
