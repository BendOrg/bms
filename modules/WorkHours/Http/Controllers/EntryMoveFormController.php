<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\WorkHours\Entries\MoveTargets;
use Modules\WorkHours\Models\Entry;

/** The Move pop-up's task list for one entry, loaded by htmx when the button is pressed (#417): one list per click, not one per row. */
class EntryMoveFormController extends Controller
{
    public function __invoke(Request $request, Entry $entry, MoveTargets $targets): View
    {
        Gate::authorize('move-wh-entries');
        abort_if($entry->getAttribute('withdrawn_at') !== null, 404);

        return view('workhours::periods._move-select', [
            'entry' => $entry,
            'targets' => $targets->all(),
            // After a refused move the list comes back with the task that was picked, if it is still offered.
            'chosen' => $request->integer('task_id'),
        ]);
    }
}
