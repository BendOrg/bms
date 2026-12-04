<?php

use Illuminate\Support\Facades\Route;
use Modules\WorkHours\Http\Controllers\DoublesController;
use Modules\WorkHours\Http\Controllers\EntryWithdrawController;
use Modules\WorkHours\Http\Controllers\ExemptionController;
use Modules\WorkHours\Http\Controllers\MyHoursController;
use Modules\WorkHours\Http\Controllers\PeriodController;
use Modules\WorkHours\Http\Controllers\ProjectController;
use Modules\WorkHours\Http\Controllers\ReportController;
use Modules\WorkHours\Http\Controllers\RecordController;
use Modules\WorkHours\Http\Controllers\TaskListController;

Route::middleware('auth')->group(function () {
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
    Route::post('/work-hours/tasks/{task}/close', [TaskListController::class, 'close']);
    Route::get('/work-hours/exemptions', [ExemptionController::class, 'index']);
    Route::post('/work-hours/exemptions', [ExemptionController::class, 'store']);
    Route::post('/work-hours/exemptions/{exemption}/withdraw', [ExemptionController::class, 'withdraw']);
    Route::get('/work-hours/periods', [PeriodController::class, 'current']);
    Route::get('/work-hours/periods/{start}', [PeriodController::class, 'overview']);
    Route::get('/work-hours/periods/{start}/shortfall', [PeriodController::class, 'shortfall']);
    Route::get('/work-hours/periods/{start}/doubles', [DoublesController::class, 'index']);
    Route::post('/work-hours/doubles/keep', [DoublesController::class, 'keep']);
    Route::get('/work-hours/periods/{start}/unapproved', [ReportController::class, 'unapproved']);
    Route::get('/work-hours/periods/{start}/summary', [ReportController::class, 'summary']);
});
