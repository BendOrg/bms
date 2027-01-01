<?php

use Illuminate\Support\Facades\Route;
use Modules\WorkHours\Http\Controllers\BillingController;
use Modules\WorkHours\Http\Controllers\BoardController;
use Modules\WorkHours\Http\Controllers\ClosedWorkController;
use Modules\WorkHours\Http\Controllers\CurrencyChoiceController;
use Modules\WorkHours\Http\Controllers\DoublesController;
use Modules\WorkHours\Http\Controllers\EntryMoveController;
use Modules\WorkHours\Http\Controllers\EntryMoveFormController;
use Modules\WorkHours\Http\Controllers\EntryQuestionController;
use Modules\WorkHours\Http\Controllers\EntryWithdrawController;
use Modules\WorkHours\Http\Controllers\ExemptionController;
use Modules\WorkHours\Http\Controllers\HouseholdTasksController;
use Modules\WorkHours\Http\Controllers\MyHoursController;
use Modules\WorkHours\Http\Controllers\OrgDealController;
use Modules\WorkHours\Http\Controllers\PaperSheetController;
use Modules\WorkHours\Http\Controllers\PeriodBillController;
use Modules\WorkHours\Http\Controllers\PeriodController;
use Modules\WorkHours\Http\Controllers\ProjectController;
use Modules\WorkHours\Http\Controllers\RecordController;
use Modules\WorkHours\Http\Controllers\ReportController;
use Modules\WorkHours\Http\Controllers\TaskListController;
use Modules\WorkHours\Http\Controllers\UploadController;

// WorkHoursServiceProvider (ModuleServiceProvider) loads this file behind `web` and `module:workhours`, so every
// route here answers 404 while work hours is off. A route that must answer while it is off goes in routes/open.php.
Route::middleware('auth')->group(function () {
    Route::get('/work-hours', MyHoursController::class)->name('wh.my-hours');
    Route::get('/work-hours/record', [RecordController::class, 'create'])->name('wh.record');
    Route::post('/work-hours/record', [RecordController::class, 'store'])->name('wh.record.store');
    Route::get('/work-hours/record/people', [RecordController::class, 'people'])->name('wh.record.people');
    Route::post('/work-hours/entries/{entry}/withdraw', EntryWithdrawController::class)->name('wh.entries.withdraw');
    Route::post('/work-hours/entries/{entry}/ask', [EntryQuestionController::class, 'ask'])->whereNumber('entry')->name('wh.entries.ask');
    Route::post('/work-hours/entries/{entry}/confirm', [EntryQuestionController::class, 'confirm'])->whereNumber('entry')->name('wh.entries.confirm');
    Route::post('/work-hours/entries/{entry}/correct', [EntryQuestionController::class, 'correct'])->whereNumber('entry')->name('wh.entries.correct');
    Route::get('/work-hours/tasks', [TaskListController::class, 'index'])->name('wh.tasks.index');
    Route::get('/work-hours/tasks/closed', ClosedWorkController::class)->name('wh.tasks.closed');
    Route::post('/work-hours/projects', [ProjectController::class, 'store'])->name('wh.projects.store');
    Route::post('/work-hours/projects/{project}/complete', [ProjectController::class, 'complete'])->name('wh.projects.complete');
    Route::post('/work-hours/projects/{project}/reopen', [ProjectController::class, 'reopen'])->name('wh.projects.reopen');
    Route::post('/work-hours/projects/{project}/rename', [ProjectController::class, 'rename'])->name('wh.projects.rename');
    Route::post('/work-hours/projects/{project}/tasks', [TaskListController::class, 'store'])->name('wh.projects.tasks.store');
    Route::post('/work-hours/tasks/{task}/decline', [TaskListController::class, 'decline'])->name('wh.tasks.decline');
    Route::post('/work-hours/tasks/{task}/reinstate', [TaskListController::class, 'reinstate'])->name('wh.tasks.reinstate');
    Route::post('/work-hours/tasks/{task}/close', [TaskListController::class, 'close'])->name('wh.tasks.close');
    Route::post('/work-hours/tasks/{task}/reopen', [TaskListController::class, 'reopen'])->name('wh.tasks.reopen');
    Route::get('/work-hours/exemptions', [ExemptionController::class, 'index'])->name('wh.exemptions.index');
    Route::post('/work-hours/exemptions', [ExemptionController::class, 'store'])->name('wh.exemptions.store');
    Route::post('/work-hours/exemptions/{exemption}/withdraw', [ExemptionController::class, 'withdraw'])->name('wh.exemptions.withdraw');
    Route::get('/work-hours/periods', [PeriodController::class, 'current'])->name('wh.periods.current');
    Route::get('/work-hours/periods/go', [PeriodController::class, 'go'])->name('wh.periods.go');
    Route::get('/work-hours/periods/{start}', [PeriodController::class, 'overview'])->name('wh.periods.show');
    Route::get('/work-hours/periods/{start}/shortfall', [PeriodController::class, 'shortfall'])->name('wh.periods.shortfall');
    Route::get('/work-hours/billing', [BillingController::class, 'current'])->name('wh.billing.current');
    Route::get('/work-hours/periods/{start}/billing', [BillingController::class, 'show'])->name('wh.periods.billing');
    Route::post('/work-hours/periods/{start}/bill', [PeriodBillController::class, 'store'])->name('wh.periods.bill');
    Route::post('/work-hours/period-bills/{bill}/withdraw', [PeriodBillController::class, 'withdraw'])->whereNumber('bill')->name('wh.period-bills.withdraw');
    Route::get('/work-hours/periods/{start}/doubles', [DoublesController::class, 'index'])->name('wh.periods.doubles');
    Route::get('/work-hours/periods/{start}/tasks', [PeriodController::class, 'tasks'])->name('wh.periods.tasks');
    Route::get('/work-hours/periods/{start}/tasks/{task}', [PeriodController::class, 'task'])->whereNumber('task')->name('wh.periods.task');
    Route::get('/work-hours/periods/{start}/households', [HouseholdTasksController::class, 'index'])->name('wh.periods.households');
    Route::get('/work-hours/periods/{start}/households/{household}', [HouseholdTasksController::class, 'household'])->whereNumber('household')->name('wh.periods.household');
    Route::get('/work-hours/periods/{start}/people/{person}', [HouseholdTasksController::class, 'person'])->whereNumber('person')->name('wh.periods.person');
    Route::get('/work-hours/entries/{entry}/move', EntryMoveFormController::class)->whereNumber('entry')->name('wh.entries.move-form');
    Route::post('/work-hours/entries/{entry}/move', EntryMoveController::class)->whereNumber('entry')->name('wh.entries.move');
    Route::post('/work-hours/doubles/keep', [DoublesController::class, 'keep'])->name('wh.doubles.keep');
    Route::get('/work-hours/reports', [ReportController::class, 'current'])->name('wh.reports.current');
    Route::get('/work-hours/periods/{start}/summary', [ReportController::class, 'summary'])->name('wh.periods.summary');
    Route::get('/work-hours/paper/print', [PaperSheetController::class, 'print'])->name('wh.paper.print');
    Route::get('/work-hours/paper', [PaperSheetController::class, 'index'])->name('wh.paper.index');
    Route::post('/work-hours/paper', [PaperSheetController::class, 'store'])->name('wh.paper.store');
    Route::get('/work-hours/paper/people', [PaperSheetController::class, 'people'])->name('wh.paper.people');
    Route::get('/work-hours/paper/{sheet}', [PaperSheetController::class, 'show'])->whereNumber('sheet')->name('wh.paper.show');
    Route::get('/work-hours/paper/{sheet}/counts-for', [PaperSheetController::class, 'countsFor'])->whereNumber('sheet')->name('wh.paper.counts-for');
    Route::post('/work-hours/paper/{sheet}/lines', [PaperSheetController::class, 'storeLine'])->whereNumber('sheet')->name('wh.paper.lines.store');
    Route::post('/work-hours/paper/{sheet}/check', [PaperSheetController::class, 'check'])->whereNumber('sheet')->name('wh.paper.check');
    Route::post('/work-hours/paper/{sheet}/withdraw', [PaperSheetController::class, 'withdraw'])->whereNumber('sheet')->name('wh.paper.withdraw');
    Route::get('/work-hours/board', [BoardController::class, 'index'])->name('wh.board.index');
    Route::get('/work-hours/board/mine', [BoardController::class, 'mine'])->name('wh.board.mine');
    Route::post('/work-hours/board', [BoardController::class, 'store'])->name('wh.board.store');
    Route::post('/work-hours/board/{job}/take', [BoardController::class, 'take'])->whereNumber('job')->name('wh.board.take');
    Route::post('/work-hours/board/{job}/give-back', [BoardController::class, 'giveBack'])->whereNumber('job')->name('wh.board.give-back');
    Route::post('/work-hours/board/{job}/complete', [BoardController::class, 'complete'])->whereNumber('job')->name('wh.board.complete');
    Route::post('/work-hours/board/{job}/reopen', [BoardController::class, 'reopen'])->whereNumber('job')->name('wh.board.reopen');
    Route::post('/work-hours/board/{job}/withdraw', [BoardController::class, 'withdraw'])->whereNumber('job')->name('wh.board.withdraw');
    Route::get('/work-hours/files/{kind}/{id}', UploadController::class)->whereNumber('id')->name('wh.files.show');
});

// Work hours' parts of the register's pages (shown there through page slots), at the register's addresses.
Route::middleware('auth')->group(function () {
    Route::post('/register/lot-owners/{owner}/currency', [CurrencyChoiceController::class, 'store'])->whereNumber('owner')->name('wh.currency.store');
    Route::post('/work-hours/my-currency/{owner}', [CurrencyChoiceController::class, 'choose'])->whereNumber('owner')->name('wh.my-currency.choose');
    Route::post('/work-hours/org-deals', [OrgDealController::class, 'store'])->name('wh.org-deals.store');
    Route::post('/work-hours/org-deals/{deal}/withdraw', [OrgDealController::class, 'withdraw'])->whereNumber('deal')->name('wh.org-deals.withdraw');
    Route::post('/register/currency-choices/{choice}/withdraw', [CurrencyChoiceController::class, 'withdraw'])->whereNumber('choice')->name('wh.currency-choices.withdraw');
});
