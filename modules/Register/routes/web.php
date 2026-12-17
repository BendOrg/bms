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
use Modules\Register\Http\Controllers\LeaversReportController;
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
    Route::get('/me', [MyDetailsController::class, 'show'])->name('register.me');
    Route::patch('/me', [MyDetailsController::class, 'update'])->name('register.me.update');
    Route::post('/me/confirm', [MyDetailsController::class, 'confirm'])->name('register.me.confirm');
    Route::middleware('can:edit-my-details')->group(function () {
        Route::post('/me/stays', [StayController::class, 'store'])->name('register.me.stays.store');
        Route::post('/me/stays/{occupancy}/leave', [StayController::class, 'leave'])->whereNumber('occupancy')->name('register.me.stays.leave');
    });

    // One's own home: the move-out-self rule needs the stay, so SelfMoveOutController checks it.
    Route::get('/me/homes/{occupancy}/move-out', [SelfMoveOutController::class, 'form'])->whereNumber('occupancy')->name('register.me.move-out');
    Route::post('/me/homes/{occupancy}/move-out', [SelfMoveOutController::class, 'store'])->whereNumber('occupancy')->name('register.me.move-out.store');

    // The help beside the role on the move-in form, asked again as the role or date changes. It tells nothing
    // about a person, so it needs no ability.
    Route::get('/register/role-help', [OccupancyController::class, 'roleHelp'])->name('register.role-help');

    // The overview sends someone who may not see the register to their own lot or their details.
    Route::get('/register', [OverviewController::class, 'index'])->name('register.overview');
    // A lot's page: whoever sees the register, or someone who lives on, sits for or owns the lot (see-lot).
    Route::get('/register/lots/{lot}', [LotController::class, 'show'])->whereNumber('lot')->name('register.lots.show');
    // A contact's page: whoever sees the register, the person themselves or their carer (see-person).
    Route::get('/contacts/{contact}', [ContactController::class, 'show'])->whereNumber('contact')->name('register.contacts.show');

    Route::middleware('can:view-register')->group(function () {
        Route::get('/register/search', [OverviewController::class, 'search'])->name('register.search');
        Route::get('/register/comings-and-goings', [ComingsAndGoingsController::class, 'index'])->name('register.comings-and-goings');
    });

    // What the nightly leavers job did (#325). It names people and their log-ins, so it also checks view-contacts.
    Route::get('/register/leavers', [LeaversReportController::class, 'index'])->middleware(['can:view-register', 'can:view-contacts'])->name('register.leavers');

    Route::get('/register/roll', [RollController::class, 'index'])->middleware('can:view-roll')->name('register.roll');

    // A page or form of the register that shows contact details also needs view-contacts, as a group's
    // ticks may give edit-register without it (#190); AbilityDefinition::$requires keeps them together.
    Route::middleware('can:edit-register')->group(function () {
        Route::get('/owner-changes', [OwnerChangeController::class, 'index'])->middleware('can:view-contacts')->name('register.owner-changes.index');
        Route::post('/owner-changes/{change}/checked', [OwnerChangeController::class, 'checked'])->whereNumber('change')->name('register.owner-changes.checked');

        // /register/lots/create is declared before {lot}, and {lot} takes numbers only.
        Route::get('/register/lots/create', [LotController::class, 'create'])->name('register.lots.create');
        Route::post('/register/lots/create', [LotController::class, 'store'])->name('register.lots.store');
        Route::get('/register/lots/{lot}/edit', [LotController::class, 'edit'])->whereNumber('lot')->name('register.lots.edit');
        Route::patch('/register/lots/{lot}/edit', [LotController::class, 'update'])->whereNumber('lot')->name('register.lots.update');
        Route::post('/register/lots/{lot}/households', [HouseholdController::class, 'store'])->whereNumber('lot')->name('register.lots.households.store');
        Route::get('/register/lots/{lot}/owners', [OwnershipController::class, 'create'])->whereNumber('lot')->middleware('can:view-contacts')->name('register.lots.owners.create');
        Route::post('/register/lots/{lot}/owners', [OwnershipController::class, 'store'])->whereNumber('lot')->name('register.lots.owners.store');
        Route::post('/register/lots/{lot}/owners/{owner}/receives-invoice', [OwnershipController::class, 'receivesInvoice'])->whereNumber(['lot', 'owner'])->name('register.lots.owners.receives-invoice');
        Route::post('/register/lot-owners/{owner}/agent', [OwnershipController::class, 'agent'])->whereNumber('owner')->name('register.lot-owners.agent');
        Route::post('/register/agencies/{contact}', [AgencyController::class, 'update'])->whereNumber('contact')->name('register.agencies.update');
        Route::post('/register/lot-owners/{owner}/end', [OwnershipController::class, 'end'])->whereNumber('owner')->name('register.lot-owners.end');
        Route::post('/register/lot-owners/{owner}/withdraw', [WithdrawController::class, 'owner'])->whereNumber('owner')->name('register.lot-owners.withdraw');
        Route::post('/register/info-packs/{row}/withdraw', [WithdrawController::class, 'infoPack'])->whereNumber('row')->name('register.info-packs.withdraw');
        Route::post('/register/lots/{lot}/withdraw', [WithdrawController::class, 'lot'])->whereNumber('lot')->name('register.lots.withdraw');
        Route::post('/register/households/{household}/withdraw', [WithdrawController::class, 'household'])->whereNumber('household')->name('register.households.withdraw');
        Route::get('/register/households/{household}/edit', [HouseholdController::class, 'edit'])->whereNumber('household')->name('register.households.edit');
        Route::patch('/register/households/{household}/edit', [HouseholdController::class, 'update'])->whereNumber('household')->name('register.households.update');
        Route::post('/register/households/{household}/managing-agent', [HouseholdAgentController::class, 'store'])->whereNumber('household')->name('register.households.managing-agent');
        Route::post('/register/household-agents/{agent}/withdraw', [HouseholdAgentController::class, 'withdraw'])->whereNumber('agent')->name('register.household-agents.withdraw');
        Route::post('/register/households/{household}/info-pack', [HouseholdController::class, 'infoPack'])->whereNumber('household')->name('register.households.info-pack');

        Route::get('/register/households/{household}/move-in', [OccupancyController::class, 'moveInForm'])->whereNumber('household')->name('register.households.move-in');
        Route::post('/register/households/{household}/move-in', [OccupancyController::class, 'moveIn'])->whereNumber('household')->name('register.households.move-in.store');
        Route::get('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOutForm'])->whereNumber('occupancy')->name('register.occupancies.move-out');
        Route::post('/register/occupancies/{occupancy}/move-out', [OccupancyController::class, 'moveOut'])->whereNumber('occupancy')->name('register.occupancies.move-out.store');
        Route::post('/register/occupancies/{occupancy}/expected-until', [OccupancyController::class, 'expectedUntil'])->whereNumber('occupancy')->name('register.occupancies.expected-until');
        Route::post('/register/occupancies/{occupancy}/receives-bills', [OccupancyController::class, 'receivesBills'])->whereNumber('occupancy')->name('register.occupancies.receives-bills');
        Route::post('/register/occupancies/{occupancy}/withdraw', [WithdrawController::class, 'occupancy'])->whereNumber('occupancy')->name('register.occupancies.withdraw');

        // Contacts. /contacts/create is declared before {contact}, and {contact} takes numbers only.
        Route::get('/contacts/create', [ContactController::class, 'create'])->name('register.contacts.create');
        Route::post('/contacts', [ContactController::class, 'store'])->name('register.contacts.store');
        Route::get('/contacts/{contact}/edit', [ContactController::class, 'edit'])->whereNumber('contact')->middleware('can:view-contacts')->name('register.contacts.edit');
        Route::patch('/contacts/{contact}/edit', [ContactController::class, 'update'])->whereNumber('contact')->middleware('can:view-contacts')->name('register.contacts.update');
        Route::patch('/contacts/{contact}/withdraw', [ContactController::class, 'withdraw'])->whereNumber('contact')->name('register.contacts.withdraw');
        Route::post('/contacts/{contact}/carers', [CarerLinkController::class, 'store'])->whereNumber('contact')->name('register.contacts.carers.store');

        Route::post('/register/carer-links/{link}/end', [CarerLinkController::class, 'end'])->whereNumber('link')->name('register.carer-links.end');
        Route::post('/register/carer-links/{link}/withdraw', [CarerLinkController::class, 'withdraw'])->whereNumber('link')->name('register.carer-links.withdraw');
    });

    Route::middleware('can:record-signatures')->group(function () {
        Route::post('/register/households/{household}/signatures', [HouseholdController::class, 'signature'])->whereNumber('household')->name('register.households.signatures.store');
        Route::post('/register/signatures/{signature}/withdraw', [WithdrawController::class, 'signature'])->whereNumber('signature')->name('register.signatures.withdraw');
    });

    Route::middleware('can:view-contacts')->group(function () {
        Route::get('/contacts', [ContactController::class, 'index'])->name('register.contacts.index');
        Route::get('/contacts/search', [ContactController::class, 'search'])->name('register.contacts.search');
        Route::get('/register/residents.csv', ResidentsCsvController::class)->name('register.residents-csv');
    });

    Route::middleware('can:add-contacts')->group(function () {
        Route::get('/contacts/add-many', [AddContactsController::class, 'create'])->name('register.contacts.add-many');
        Route::post('/contacts/add-many', [AddContactsController::class, 'store'])->name('register.contacts.add-many.store');
    });

    // The log-in controls are a system admin's, which is not an ability: ContactLoginController checks it, with its own message.
    Route::post('/contacts/{contact}/login', [ContactLoginController::class, 'flag'])->whereNumber('contact')->name('register.contacts.login.flag');
    Route::post('/contacts/{contact}/two-step/reset', [ContactLoginController::class, 'resetTwoStep'])->whereNumber('contact')->name('register.contacts.two-step.reset');
    Route::patch('/contacts/{contact}/switch-off', [ContactLoginController::class, 'switchOff'])->whereNumber('contact')->name('register.contacts.switch-off');
    Route::patch('/contacts/{contact}/switch-on', [ContactLoginController::class, 'switchOn'])->whereNumber('contact')->name('register.contacts.switch-on');

    Route::get('/register/final-accounts', [FinalAccountController::class, 'index'])->middleware('can:view-final-accounts')->name('register.final-accounts.index');
    Route::patch('/register/final-accounts/{finalAccount}/done', [FinalAccountController::class, 'done'])->whereNumber('finalAccount')->middleware('can:mark-final-accounts')->name('register.final-accounts.done');

    // An owner keeps the tenancies of their own lot. The lot is found (a withdrawn one too), the owner's right
    // on it checked, then LotOwnerControls asks for a current lot: once for the whole group.
    Route::middleware(['can:manage-tenancies-on,lot', LotOwnerControls::class])->group(function () {
        Route::get('/my-lots/{lot}/tenants/new', [OwnerTenancyController::class, 'create'])->whereNumber('lot')->name('register.my-lots.tenants.create');
        Route::post('/my-lots/{lot}/tenants/lookup', [OwnerTenancyController::class, 'lookup'])->whereNumber('lot')->name('register.my-lots.tenants.lookup');
        Route::post('/my-lots/{lot}/tenants', [OwnerTenancyController::class, 'store'])->whereNumber('lot')->name('register.my-lots.tenants.store');
        Route::get('/my-lots/{lot}/stays/{occupancy}/move-out', [OwnerTenancyController::class, 'moveOutForm'])->whereNumber(['lot', 'occupancy'])->name('register.my-lots.stays.move-out');
        Route::post('/my-lots/{lot}/stays/{occupancy}/move-out', [OwnerTenancyController::class, 'moveOut'])->whereNumber(['lot', 'occupancy'])->name('register.my-lots.stays.move-out.store');
        Route::post('/my-lots/{lot}/households/{household}/managing-agent', [HouseholdAgentController::class, 'storeForOwner'])->whereNumber(['lot', 'household'])->name('register.my-lots.households.managing-agent');
        Route::post('/my-lots/{lot}/lot-owners/{owner}/agent', [OwnershipController::class, 'agentForOwner'])->whereNumber(['lot', 'owner'])->name('register.my-lots.lot-owners.agent');
        Route::post('/my-lots/{lot}/agencies/{contact}', [AgencyController::class, 'updateForOwner'])->whereNumber(['lot', 'contact'])->name('register.my-lots.agencies.update');
        Route::post('/my-lots/{lot}/household-agents/{agent}/withdraw', [HouseholdAgentController::class, 'withdrawForOwner'])->whereNumber(['lot', 'agent'])->name('register.my-lots.household-agents.withdraw');
        Route::post('/my-lots/{lot}/stays/{occupancy}/expected-until', [OwnerTenancyController::class, 'expectedUntil'])->whereNumber(['lot', 'occupancy'])->name('register.my-lots.stays.expected-until');
        Route::post('/my-lots/{lot}/stays/{occupancy}/withdraw', [OwnerTenancyController::class, 'withdraw'])->whereNumber(['lot', 'occupancy'])->name('register.my-lots.stays.withdraw');
    });

    // Community groups: focus groups, teams and committees, and their convenors (#186).
    // The group pages list people by name, so they also check view-contacts (#327).
    Route::middleware(['can:manage-groups', 'can:view-contacts'])->group(function () {
        Route::get('/register/groups', [GroupController::class, 'index'])->name('register.groups.index');
        Route::post('/register/groups', [GroupController::class, 'store'])->name('register.groups.store');
        Route::get('/register/groups/{communityGroup}', [GroupController::class, 'show'])->whereNumber('communityGroup')->name('register.groups.show');
        Route::patch('/register/groups/{communityGroup}', [GroupController::class, 'rename'])->whereNumber('communityGroup')->name('register.groups.rename');
        Route::post('/register/groups/{communityGroup}/withdraw', [GroupController::class, 'withdraw'])->whereNumber('communityGroup')->name('register.groups.withdraw');
        Route::post('/register/groups/{communityGroup}/convenors', [GroupController::class, 'addConvenor'])->whereNumber('communityGroup')->name('register.groups.convenors.store');
        Route::post('/register/groups/{communityGroup}/convenors/{contact}/stand-down', [GroupController::class, 'standDown'])->whereNumber(['communityGroup', 'contact'])->name('register.groups.convenors.stand-down');
    });
});
