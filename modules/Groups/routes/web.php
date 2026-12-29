<?php

use Illuminate\Support\Facades\Route;
use Modules\Groups\Http\Controllers\GroupController;
use Modules\Groups\Http\Controllers\JoinController;
use Modules\Groups\Http\Controllers\MemberController;
use Modules\Groups\Http\Controllers\RequestController;
use Modules\Groups\Http\Controllers\RoleController;

Route::middleware('auth')->group(function () {
    // From My details, which needs no view ability: edit-my-details alone (the read-only auditor has not got it).
    Route::middleware('can:edit-my-details')->group(function () {
        Route::post('/groups/{communityGroup}/join', [JoinController::class, 'join'])->whereNumber('communityGroup')->middleware('throttle:group-joins')->name('groups.join');
        Route::post('/groups/{communityGroup}/leave', [JoinController::class, 'leave'])->whereNumber('communityGroup')->name('groups.leave');
        Route::post('/groups/requests/{membership}/cancel', [JoinController::class, 'cancel'])->whereNumber('membership')->name('groups.requests.cancel');
    });
    // Everyone who takes part sees the tree. Who changes a group's members is the gate manage-members-of,
    // asked in MemberController for the group at hand.
    Route::middleware('can:view-groups')->group(function () {
        Route::get('/groups', [GroupController::class, 'index'])->name('groups.index');
        Route::get('/groups/{communityGroup}', [GroupController::class, 'show'])->whereNumber('communityGroup')->name('groups.show');
        Route::post('/groups/{communityGroup}/members', [MemberController::class, 'store'])->whereNumber('communityGroup')->name('groups.members.store');
        Route::post('/groups/memberships/{membership}/end', [MemberController::class, 'end'])->whereNumber('membership')->name('groups.members.end');
        Route::post('/groups/memberships/{membership}/withdraw', [MemberController::class, 'withdraw'])->whereNumber('membership')->name('groups.memberships.withdraw');
        Route::post('/groups/requests/{membership}/accept', [RequestController::class, 'accept'])->whereNumber('membership')->name('groups.requests.accept');
        Route::post('/groups/requests/{membership}/refuse', [RequestController::class, 'refuse'])->whereNumber('membership')->name('groups.requests.refuse');
    });

    Route::middleware(['can:view-groups', 'can:manage-groups'])->group(function () {
        Route::post('/groups', [GroupController::class, 'store'])->name('groups.store');
        Route::patch('/groups/{communityGroup}', [GroupController::class, 'rename'])->whereNumber('communityGroup')->name('groups.rename');
        Route::post('/groups/{communityGroup}/move', [GroupController::class, 'move'])->whereNumber('communityGroup')->name('groups.move');
        Route::post('/groups/{communityGroup}/withdraw', [GroupController::class, 'withdraw'])->whereNumber('communityGroup')->name('groups.withdraw');
    });

    Route::middleware(['can:view-group-members', 'can:manage-group-roles'])->group(function () {
        Route::post('/groups/{communityGroup}/roles', [RoleController::class, 'store'])->whereNumber('communityGroup')->name('groups.roles.store');
        Route::post('/groups/roles/{role}/end', [RoleController::class, 'end'])->whereNumber('role')->name('groups.roles.end');
        Route::post('/groups/roles/{role}/withdraw', [RoleController::class, 'withdraw'])->whereNumber('role')->name('groups.roles.withdraw');
    });
});
