<?php

use Illuminate\Support\Facades\Route;
use Modules\Register\Http\Controllers\AddContactsController;
use Modules\Register\Http\Controllers\AgencyController;
use Modules\Register\Http\Controllers\CarerLinkController;
use Modules\Register\Http\Controllers\ComingsAndGoingsController;
use Modules\Register\Http\Controllers\ContactController;
use Modules\Register\Http\Controllers\ContactLoginController;
use Modules\Register\Http\Controllers\FinalAccountController;
use Modules\Register\Http\Controllers\GroupController;
use Modules\Register\Http\Controllers\HouseholdAgentController;
use Modules\Register\Http\Controllers\HouseholdController;
use Modules\Register\Http\Controllers\LotController;
use Modules\Register\Http\Controllers\MyDetailsController;
use Modules\Register\Http\Controllers\OccupancyController;
use Modules\Register\Http\Controllers\OverviewController;
use Modules\Register\Http\Controllers\OwnerChangeController;
use Modules\Register\Http\Controllers\OwnershipController;
use Modules\Register\Http\Controllers\OwnerTenancyController;
use Modules\Register\Http\Controllers\ResidentsCsvController;
use Modules\Register\Http\Controllers\RollController;
use Modules\Register\Http\Controllers\SelfMoveOutController;
use Modules\Register\Http\Controllers\StayController;
use Modules\Register\Http\Controllers\WithdrawController;
use Modules\Register\Http\Middleware\LotOwnerControls;

/*
 * Who may use a route is part of the route (#188): each group below names its ability, and
 * RouteAbilitiesTest checks that every Register route has one. The few that decide per record (a lot,
 * a person, one's own home or details) or are for system admins only are listed in that test, with why.
 */
Route::middleware('auth')->group(function () {
    // One's own details. Reading them needs no ability; MyDetailsController refuses a read-only log-in a change.
    Route::get('/me', [MyDetailsController::class, 'show'])->name('me');
    Route::patch('/me', [MyDetailsController::class, 'update']);
    Route::post('/me/confirm', [MyDetailsController::class, 'confirm']);
    Route::middleware('can:edit-my-details')->group(function () {
        Route::post('/me/stays', [StayController::class, 'store']);
        Route::post('/me/stays/{occupancy}/leave', [StayController::class, 'leave'])->whereNumber('occupancy');
    });

    // One's own home: the move-out-self rule needs the stay, so SelfMoveOutController checks it.
    Route::get('/me/homes/{occupancy}/move-out', [SelfMoveOutController::class, 'form'])->whereNumber('occupancy');
    Route::post('/me/homes/{occupancy}/move-out', [SelfMoveOutController::class, 'store'])->whereNumber('occupancy');

    // The overview sends someone who may not see the register to their own lot or their details.
    Route::get('/register', [OverviewController::class, 'index']);
    // A lot's page: whoever sees the register, or someone who lives on, sits for or owns the lot (see-lot).
    Route::get('/register/lots/{lot}', [LotController::class, 'show'])->whereNumber('lot');
    // A contact's page: whoever sees the register, the person themselves or their carer (see-person).
    Route::get('/contacts/{contact}', [ContactController::class, 'show'])->whereNumber('contact')->name('contacts.show');

    Route::middleware('can:view-register')->group(function () {
        Route::get('/register/search', [OverviewController::class, 'search']);
        Route::get('/register/comings-and-goings', [ComingsAndGoingsController::class, 'index']);
    });

    Route::get('/register/roll', [RollController::class, 'index'])->middleware('can:view-roll');

    // A page or form of the register that shows contact details also needs view-contacts, as a group's
    // ticks may give edit-register without it (#190); AbilityDefinition::$requires keeps them together.
    Route::middleware('can:edit-register')->group(function () {
        Route::get('/owner-changes', [OwnerChangeController::class, 'index'])->middleware('can:view-contacts');
        Route::post('/owner-changes/{change}/checked', [OwnerChangeController::class, 'checked'])->whereNumber('change');

        // /register/lots/create is declared before {lot}, and {lot} takes numbers only.
        Route::get('/register/lots/create', [LotController::class, 'create']);
        Route::post('/register/lots/create', [LotController::class, 'store']);
        Route::get('/register/lots/{lot}/edit', [LotController::class, 'edit'])->whereNumber('lot');
        Route::patch('/register/lots/{lot}/edit', [LotController::class, 'update'])->whereNumber('lot');
        Route::post('/register/lots/{lot}/households', [HouseholdController::class, 'store'])->whereNumber('lot');
        Route::get('/register/lots/{lot}/owners', [OwnershipController::class, 'create'])->whereNumber('lot')->middleware('can:view-contacts');
        Route::post('/register/lots/{lot}/owners', [OwnershipController::class, 'store'])->whereNumber('lot');
        Route::post('/register/lots/{lot}/owners/{owner}/receives-invoice', [OwnershipController::class, 'receivesInvoice'])->whereNumber(['lot', 'owner']);
        Route::post('/register/lot-owners/{owner}/agent', [OwnershipController::class, 'agent'])->whereNumber('owner');
        Route::post('/register/agencies/{contact}', [AgencyController::class, 'update'])->whereNumber('contact');
        Route::post('/register/lot-owners/{owner}/end', [OwnershipController::class, 'end'])->whereNumber('owner');
        Route::post('/register/lot-owners/{owner}/withdraw', [WithdrawController::class, 'owner'])->whereNumber('owner');
        Route::post('/register/info-packs/{row}/withdraw', [WithdrawController::class, 'infoPack'])->whereNumber('row');
        Route::post('/register/lots/{lot}/withdraw', [WithdrawController::class, 'lot'])->whereNumber('lot');
        Route::post('/register/households/{household}/withdraw', [WithdrawController::class, 'household'])->whereNumber('household');
        Route::get('/register/households/{household}/edit', [HouseholdController::class, 'edit'])->whereNumber('household');
        Route::patch('/register/households/{household}/edit', [HouseholdController::class, 'update'])->whereNumber('household');
        Route::post('/register/households/{household}/managing-agent', [HouseholdAgentController::class, 'store'])->whereNumber('household');
        Route::post('/register/household-agents/{agent}/withdraw', [HouseholdAgentController::class, 'withdraw'])->whereNumber('agent');
        Route::post('/register/households/{household}/info-pack', [HouseholdController::class, 'infoPack'])->whereNumber('household');

        Route::get('/register/households/{household}/move-in', [OccupancyController::class, 'moveInForm'])->whereNumber('household');
        Route::post('/register/households/{household}/move-in', [OccupancyController::class, 'moveIn'])->whereNumber('household');
        Route::get('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOutForm'])->whereNumber('occupancy');
        Route::post('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOut'])->whereNumber('occupancy');
        Route::post('/register/occupancies/{occupancy}/receives-bills', [OccupancyController::class, 'receivesBills'])->whereNumber('occupancy');
        Route::post('/register/occupancies/{occupancy}/withdraw', [WithdrawController::class, 'occupancy'])->whereNumber('occupancy');

        // Contacts. /contacts/create is declared before {contact}, and {contact} takes numbers only.
        Route::get('/contacts/create', [ContactController::class, 'create']);
        Route::post('/contacts', [ContactController::class, 'store']);
        Route::get('/contacts/{contact}/edit', [ContactController::class, 'edit'])->whereNumber('contact')->middleware('can:view-contacts');
        Route::patch('/contacts/{contact}/edit', [ContactController::class, 'update'])->whereNumber('contact')->middleware('can:view-contacts');
        Route::patch('/contacts/{contact}/withdraw', [ContactController::class, 'withdraw'])->whereNumber('contact');
        Route::post('/contacts/{contact}/carers', [CarerLinkController::class, 'store'])->whereNumber('contact');

        Route::post('/register/carer-links/{link}/end', [CarerLinkController::class, 'end'])->whereNumber('link');
        Route::post('/register/carer-links/{link}/withdraw', [CarerLinkController::class, 'withdraw'])->whereNumber('link');
    });

    Route::middleware('can:record-signatures')->group(function () {
        Route::post('/register/households/{household}/signatures', [HouseholdController::class, 'signature'])->whereNumber('household');
        Route::post('/register/signatures/{signature}/withdraw', [WithdrawController::class, 'signature'])->whereNumber('signature');
    });

    Route::middleware('can:view-contacts')->group(function () {
        Route::get('/contacts', [ContactController::class, 'index']);
        Route::get('/contacts/search', [ContactController::class, 'search']);
        Route::get('/register/residents.csv', ResidentsCsvController::class);
    });

    Route::middleware('can:add-contacts')->group(function () {
        Route::get('/contacts/add-many', [AddContactsController::class, 'create']);
        Route::post('/contacts/add-many', [AddContactsController::class, 'store']);
    });

    // The log-in controls are a system admin's, which is not an ability: ContactLoginController checks it, with its own message.
    Route::post('/contacts/{contact}/login', [ContactLoginController::class, 'flag'])->whereNumber('contact')->name('contacts.login.flag');
    Route::post('/contacts/{contact}/two-step/reset', [ContactLoginController::class, 'resetTwoStep'])->whereNumber('contact')->name('contacts.two-step.reset');
    Route::patch('/contacts/{contact}/switch-off', [ContactLoginController::class, 'switchOff'])->whereNumber('contact');
    Route::patch('/contacts/{contact}/switch-on', [ContactLoginController::class, 'switchOn'])->whereNumber('contact');

    Route::get('/register/final-accounts', [FinalAccountController::class, 'index'])->middleware('can:view-final-accounts');
    Route::patch('/register/final-accounts/{finalAccount}/done', [FinalAccountController::class, 'done'])->whereNumber('finalAccount')->middleware('can:mark-final-accounts');

    // An owner keeps the tenancies of their own lot. The lot is found (a withdrawn one too), the owner's right
    // on it checked, then LotOwnerControls asks for a current lot: once for the whole group.
    Route::middleware(['can:manage-tenancies-on,lot', LotOwnerControls::class])->group(function () {
        Route::get('/my-lots/{lot}/tenants/new', [OwnerTenancyController::class, 'create'])->whereNumber('lot');
        Route::post('/my-lots/{lot}/tenants/lookup', [OwnerTenancyController::class, 'lookup'])->whereNumber('lot');
        Route::post('/my-lots/{lot}/tenants', [OwnerTenancyController::class, 'store'])->whereNumber('lot');
        Route::get('/my-lots/{lot}/stays/{occupancy}/move-out', [OwnerTenancyController::class, 'moveOutForm'])->whereNumber(['lot', 'occupancy']);
        Route::post('/my-lots/{lot}/stays/{occupancy}/move-out', [OwnerTenancyController::class, 'moveOut'])->whereNumber(['lot', 'occupancy']);
        Route::post('/my-lots/{lot}/households/{household}/managing-agent', [HouseholdAgentController::class, 'storeForOwner'])->whereNumber(['lot', 'household']);
        Route::post('/my-lots/{lot}/lot-owners/{owner}/agent', [OwnershipController::class, 'agentForOwner'])->whereNumber(['lot', 'owner']);
        Route::post('/my-lots/{lot}/agencies/{contact}', [AgencyController::class, 'updateForOwner'])->whereNumber(['lot', 'contact']);
        Route::post('/my-lots/{lot}/household-agents/{agent}/withdraw', [HouseholdAgentController::class, 'withdrawForOwner'])->whereNumber(['lot', 'agent']);
        Route::post('/my-lots/{lot}/stays/{occupancy}/withdraw', [OwnerTenancyController::class, 'withdraw'])->whereNumber(['lot', 'occupancy']);
    });

    // Community groups: focus groups, teams and committees, and their convenors (#186).
    Route::middleware('can:manage-groups')->group(function () {
        Route::get('/register/groups', [GroupController::class, 'index']);
        Route::post('/register/groups', [GroupController::class, 'store']);
        Route::get('/register/groups/{communityGroup}', [GroupController::class, 'show'])->whereNumber('communityGroup');
        Route::patch('/register/groups/{communityGroup}', [GroupController::class, 'rename'])->whereNumber('communityGroup');
        Route::post('/register/groups/{communityGroup}/withdraw', [GroupController::class, 'withdraw'])->whereNumber('communityGroup');
        Route::post('/register/groups/{communityGroup}/convenors', [GroupController::class, 'addConvenor'])->whereNumber('communityGroup');
        Route::post('/register/groups/{communityGroup}/convenors/{contact}/stand-down', [GroupController::class, 'standDown'])->whereNumber(['communityGroup', 'contact']);
    });
});
