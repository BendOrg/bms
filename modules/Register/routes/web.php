<?php

use Illuminate\Support\Facades\Route;
use Modules\Register\Http\Controllers\CarerLinkController;
use Modules\Register\Http\Controllers\CorrectionController;
use Modules\Register\Http\Controllers\FinalAccountController;
use Modules\Register\Http\Controllers\HouseholdController;
use Modules\Register\Http\Controllers\LotController;
use Modules\Register\Http\Controllers\MyDetailsController;
use Modules\Register\Http\Controllers\OccupancyController;
use Modules\Register\Http\Controllers\OverviewController;
use Modules\Register\Http\Controllers\OwnershipController;
use Modules\Register\Http\Controllers\PersonController;
use Modules\Register\Http\Controllers\ResidentsCsvController;
use Modules\Register\Http\Controllers\StayController;
use Modules\Register\Http\Controllers\WithdrawController;

Route::middleware('auth')->group(function () {
    Route::get('/me', [MyDetailsController::class, 'show']);
    Route::patch('/me', [MyDetailsController::class, 'update']);
    Route::post('/me/confirm', [MyDetailsController::class, 'confirm']);
    Route::post('/me/stays', [StayController::class, 'store']);
    Route::post('/me/stays/{occupancy}/leave', [StayController::class, 'leave'])->whereNumber('occupancy');
    Route::post('/me/correction', [MyDetailsController::class, 'correction']);

    Route::get('/register/corrections', [CorrectionController::class, 'index']);
    Route::patch('/register/corrections/{changeRequest}/done', [CorrectionController::class, 'done'])->whereNumber('changeRequest');

    Route::get('/register', [OverviewController::class, 'index']);
    Route::get('/register/search', [OverviewController::class, 'search']);

    // /register/lots/create is declared before {lot}, and {lot} takes numbers only.
    Route::get('/register/lots/create', [LotController::class, 'create']);
    Route::post('/register/lots/create', [LotController::class, 'store']);
    Route::get('/register/lots/{lot}', [LotController::class, 'show'])->whereNumber('lot');
    Route::get('/register/lots/{lot}/edit', [LotController::class, 'edit'])->whereNumber('lot');
    Route::patch('/register/lots/{lot}/edit', [LotController::class, 'update'])->whereNumber('lot');
    Route::post('/register/lots/{lot}/households', [HouseholdController::class, 'store'])->whereNumber('lot');
    Route::get('/register/lots/{lot}/owners', [OwnershipController::class, 'create'])->whereNumber('lot');
    Route::post('/register/lots/{lot}/owners', [OwnershipController::class, 'store'])->whereNumber('lot');
    Route::post('/register/lots/{lot}/owners/{owner}/receives-invoice', [OwnershipController::class, 'receivesInvoice'])->whereNumber(['lot', 'owner']);
    Route::post('/register/lot-owners/{owner}/end', [OwnershipController::class, 'end'])->whereNumber('owner');
    Route::post('/register/lot-owners/{owner}/withdraw', [WithdrawController::class, 'owner'])->whereNumber('owner');
    Route::post('/register/agreements/{agreement}/withdraw', [WithdrawController::class, 'agreement'])->whereNumber('agreement');
    Route::get('/register/households/{household}/edit', [HouseholdController::class, 'edit'])->whereNumber('household');
    Route::patch('/register/households/{household}/edit', [HouseholdController::class, 'update'])->whereNumber('household');
    Route::post('/register/households/{household}/agreements', [HouseholdController::class, 'agreement'])->whereNumber('household');

    Route::get('/register/households/{household}/move-in', [OccupancyController::class, 'moveInForm'])->whereNumber('household');
    Route::post('/register/households/{household}/move-in', [OccupancyController::class, 'moveIn'])->whereNumber('household');
    Route::get('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOutForm'])->whereNumber('occupancy');
    Route::post('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOut'])->whereNumber('occupancy');
    Route::post('/register/occupancies/{occupancy}/withdraw', [WithdrawController::class, 'occupancy'])->whereNumber('occupancy');
    // /register/people/create is declared before {person}, and {person} takes numbers only.
    Route::get('/register/people/create', [PersonController::class, 'create']);
    Route::post('/register/people/create', [PersonController::class, 'store']);
    Route::get('/register/people/{person}', [PersonController::class, 'show'])->whereNumber('person');
    Route::get('/register/people/{person}/edit', [PersonController::class, 'edit'])->whereNumber('person');
    Route::patch('/register/people/{person}/edit', [PersonController::class, 'update'])->whereNumber('person');
    Route::post('/register/people/{person}/invite', [PersonController::class, 'invite'])->whereNumber('person');
    Route::post('/register/people/{person}/withdraw', [PersonController::class, 'withdraw'])->whereNumber('person');
    Route::post('/register/people/{person}/carers', [CarerLinkController::class, 'store'])->whereNumber('person');
    Route::post('/register/carer-links/{link}/end', [CarerLinkController::class, 'end'])->whereNumber('link');
    Route::post('/register/carer-links/{link}/withdraw', [CarerLinkController::class, 'withdraw'])->whereNumber('link');

    Route::get('/register/final-accounts', [FinalAccountController::class, 'index']);
    Route::patch('/register/final-accounts/{finalAccount}/done', [FinalAccountController::class, 'done'])->whereNumber('finalAccount');
    Route::get('/register/residents.csv', ResidentsCsvController::class);

    Route::get('/register/role-help', [OccupancyController::class, 'roleHelp']);
});
