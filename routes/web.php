<?php

use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::view('/', 'home');

    Route::get('/partials/server-time', fn () => view('partials.server-time'));
});
