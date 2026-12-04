<?php

use Illuminate\Support\Facades\Route;
use Modules\WorkHours\Http\Controllers\ProjectController;
use Modules\WorkHours\Http\Controllers\TaskListController;

Route::middleware('auth')->group(function () {
    Route::get('/work-hours/tasks', [TaskListController::class, 'index']);
    Route::post('/work-hours/projects', [ProjectController::class, 'store']);
    Route::post('/work-hours/projects/{project}/complete', [ProjectController::class, 'complete']);
    Route::post('/work-hours/projects/{project}/tasks', [TaskListController::class, 'store']);
    Route::post('/work-hours/tasks/{task}/approve', [TaskListController::class, 'approve']);
    Route::post('/work-hours/tasks/{task}/decline', [TaskListController::class, 'decline']);
    Route::post('/work-hours/tasks/{task}/close', [TaskListController::class, 'close']);
});
