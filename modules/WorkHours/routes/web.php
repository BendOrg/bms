<?php

use Illuminate\Support\Facades\Route;
use Modules\WorkHours\Http\Controllers\BoardController;
use Modules\WorkHours\Http\Controllers\CurrencyChoiceController;
use Modules\WorkHours\Http\Controllers\DoublesController;
use Modules\WorkHours\Http\Controllers\EntryWithdrawController;
use Modules\WorkHours\Http\Controllers\ExemptionController;
use Modules\WorkHours\Http\Controllers\MyHoursController;
use Modules\WorkHours\Http\Controllers\PaperSheetController;
use Modules\WorkHours\Http\Controllers\PeriodBillController;
use Modules\WorkHours\Http\Controllers\PeriodController;
use Modules\WorkHours\Http\Controllers\ProjectController;
use Modules\WorkHours\Http\Controllers\RecordController;
use Modules\WorkHours\Http\Controllers\ReportController;
use Modules\WorkHours\Http\Controllers\RoleHelpController;
use Modules\WorkHours\Http\Controllers\TaskListController;
use Modules\WorkHours\Http\Controllers\UploadController;

Route::middleware(['auth', 'module:workhours'])->group(function () {
    Route::get('/work-hours', MyHoursController::class);
    Route::get('/work-hours/record', [RecordController::class, 'create']);
    Route::post('/work-hours/record', [RecordController::class, 'store']);
    Route::post('/work-hours/entries/{entry}/withdraw', EntryWithdrawController::class);
    Route::get('/work-hours/tasks', [TaskListController::class, 'index']);
    Route::post('/work-hours/projects', [ProjectController::class, 'store']);
    Route::post('/work-hours/projects/{project}/complete', [ProjectController::class, 'complete']);
    Route::post('/work-hours/projects/{project}/tasks', [TaskListController::class, 'store']);
    Route::post('/work-hours/tasks/{task}/approve', [TaskListController::class, 'approve']);
    Route::post('/work-hours/tasks/{task}/decline', [TaskListController::class, 'decline']);
    Route::post('/work-hours/tasks/{task}/reinstate', [TaskListController::class, 'reinstate']);
    Route::post('/work-hours/tasks/{task}/close', [TaskListController::class, 'close']);
    Route::get('/work-hours/exemptions', [ExemptionController::class, 'index']);
    Route::post('/work-hours/exemptions', [ExemptionController::class, 'store']);
    Route::post('/work-hours/exemptions/{exemption}/withdraw', [ExemptionController::class, 'withdraw']);
    Route::get('/work-hours/periods', [PeriodController::class, 'current']);
    Route::get('/work-hours/periods/{start}', [PeriodController::class, 'overview']);
    Route::get('/work-hours/periods/{start}/shortfall', [PeriodController::class, 'shortfall']);
    Route::post('/work-hours/periods/{start}/bill', [PeriodBillController::class, 'store']);
    Route::post('/work-hours/period-bills/{bill}/withdraw', [PeriodBillController::class, 'withdraw'])->whereNumber('bill');
    Route::get('/work-hours/periods/{start}/doubles', [DoublesController::class, 'index']);
    Route::get('/work-hours/periods/{start}/tasks/{task}', [PeriodController::class, 'task'])->whereNumber('task');
    Route::post('/work-hours/doubles/keep', [DoublesController::class, 'keep']);
    Route::get('/work-hours/reports', [ReportController::class, 'current']);
    Route::get('/work-hours/periods/{start}/unapproved', [ReportController::class, 'unapproved']);
    Route::get('/work-hours/periods/{start}/summary', [ReportController::class, 'summary']);
    Route::get('/work-hours/paper/print', [PaperSheetController::class, 'print']);
    Route::get('/work-hours/paper', [PaperSheetController::class, 'index']);
    Route::post('/work-hours/paper', [PaperSheetController::class, 'store']);
    Route::get('/work-hours/paper/{sheet}', [PaperSheetController::class, 'show'])->whereNumber('sheet');
    Route::post('/work-hours/paper/{sheet}/lines', [PaperSheetController::class, 'storeLine'])->whereNumber('sheet');
    Route::post('/work-hours/paper/{sheet}/check', [PaperSheetController::class, 'check'])->whereNumber('sheet');
    Route::post('/work-hours/paper/{sheet}/withdraw', [PaperSheetController::class, 'withdraw'])->whereNumber('sheet');
    Route::get('/work-hours/board', [BoardController::class, 'index']);
    Route::get('/work-hours/board/mine', [BoardController::class, 'mine']);
    Route::post('/work-hours/board', [BoardController::class, 'store']);
    Route::post('/work-hours/board/{job}/take', [BoardController::class, 'take'])->whereNumber('job');
    Route::post('/work-hours/board/{job}/give-back', [BoardController::class, 'giveBack'])->whereNumber('job');
    Route::post('/work-hours/board/{job}/claim', [BoardController::class, 'claim'])->whereNumber('job');
    Route::post('/work-hours/board/{job}/done', [BoardController::class, 'done'])->whereNumber('job');
    Route::post('/work-hours/board/{job}/not-finished', [BoardController::class, 'notFinished'])->whereNumber('job');
    Route::post('/work-hours/board/{job}/withdraw', [BoardController::class, 'withdraw'])->whereNumber('job');
    Route::get('/work-hours/files/{kind}/{id}', UploadController::class)->whereNumber('id');
});

// Work hours' parts of the register's pages (shown there through page slots), at the register's addresses.
Route::middleware(['auth', 'module:workhours'])->group(function () {
    Route::post('/register/lot-owners/{owner}/currency', [CurrencyChoiceController::class, 'store'])->whereNumber('owner');
    Route::post('/register/currency-choices/{choice}/withdraw', [CurrencyChoiceController::class, 'withdraw'])->whereNumber('choice');
});
// Answers an empty help while work hours is off, as the move-in form may still ask.
Route::get('/register/role-help', RoleHelpController::class)->middleware('auth');
