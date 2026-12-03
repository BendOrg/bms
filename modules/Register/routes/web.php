<?php

use Illuminate\Support\Facades\Route;
use Modules\Register\Http\Controllers\OccupancyController;

Route::middleware('auth')->group(function () {
    Route::get('/register/households/{household}/move-in', [OccupancyController::class, 'moveInForm'])->whereNumber('household');
    Route::post('/register/households/{household}/move-in', [OccupancyController::class, 'moveIn'])->whereNumber('household');
    Route::get('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOutForm'])->whereNumber('occupancy');
    Route::post('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOut'])->whereNumber('occupancy');
    Route::get('/register/role-help', [OccupancyController::class, 'roleHelp']);
});
