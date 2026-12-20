<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\WorkHours\Entries\MoveEntry;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\PeriodCalendar;

/** Moves one entry to another task from the period's task page (#417). */
class EntryMoveController extends Controller
{
    public function __invoke(Request $request, Entry $entry, MoveEntry $move, PeriodCalendar $calendar): RedirectResponse
    {
        Gate::authorize('move-wh-entries');

        $data = $request->validate(['task_id' => ['required', 'integer', 'exists:wh_tasks,id']], [
            'task_id.required' => 'Pick the task to move the entry to.',
            'task_id.exists' => 'Pick an approved task that is still open.',
        ]);

        $from = $entry->task_id;
        $period = $calendar->containing(CarbonImmutable::parse((string) ($entry->count_in_period ?? $entry->work_date))->startOfDay());
        $to = Task::query()->with('project.group.parent')->findOrFail((int) $data['task_id']);

        try {
            $move->move($entry, $to, $request->user());
        } catch (ValidationException $refused) {
            return back()->withErrors($refused->errors())->withInput($request->only('task_id', 'dialog'));
        }

        $path = $to->project->group->label().' › '.$to->project->name.' › '.$to->name;

        return redirect()->route('wh.periods.task', ['start' => $period->key(), 'task' => $from])
            ->with('status', 'The entry is moved to '.$path.'.');
    }
}
