<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'home');

Route::get('/partials/server-time', fn () => view('partials.server-time'));
