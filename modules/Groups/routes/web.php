<?php

use Illuminate\Support\Facades\Route;
use Modules\Groups\Http\Controllers\GroupController;

// The groups' pages, all under /groups/ (CLAUDE.md, "Persistent names"). Groups is a base module, always on, so
// its provider loads this file behind `web` only. Who may use a route is part of the route (#188).
Route::middleware('auth')->group(function () {
    // Community groups: focus groups, teams and committees, and their convenors (#186).
    // The group pages list people by name, so they also check view-contacts (#327).
    Route::middleware(['can:manage-groups', 'can:view-contacts'])->group(function () {
        Route::get('/groups', [GroupController::class, 'index'])->name('groups.index');
        Route::post('/groups', [GroupController::class, 'store'])->name('groups.store');
        Route::get('/groups/{communityGroup}', [GroupController::class, 'show'])->whereNumber('communityGroup')->name('groups.show');
        Route::patch('/groups/{communityGroup}', [GroupController::class, 'rename'])->whereNumber('communityGroup')->name('groups.rename');
        Route::post('/groups/{communityGroup}/move', [GroupController::class, 'move'])->whereNumber('communityGroup')->name('groups.move');
        Route::post('/groups/{communityGroup}/withdraw', [GroupController::class, 'withdraw'])->whereNumber('communityGroup')->name('groups.withdraw');
        Route::post('/groups/{communityGroup}/convenors', [GroupController::class, 'addConvenor'])->whereNumber('communityGroup')->name('groups.convenors.store');
        Route::post('/groups/{communityGroup}/convenors/{contact}/stand-down', [GroupController::class, 'standDown'])->whereNumber(['communityGroup', 'contact'])->name('groups.convenors.stand-down');
    });
});
