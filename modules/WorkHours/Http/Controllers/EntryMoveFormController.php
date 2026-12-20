<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\WorkHours\Entries\MoveTargets;
use Modules\WorkHours\Models\Entry;

/** The Move pop-up's task list for one entry, loaded by htmx when the button is pressed (#417): one list per click, not one per row. */
class EntryMoveFormController extends Controller
{
    public function __invoke(Entry $entry, MoveTargets $targets): View
    {
        Gate::authorize('move-wh-entries');
        abort_if($entry->getAttribute('withdrawn_at') !== null, 404);

        return view('workhours::periods._move-select', [
            'entry' => $entry,
            'targets' => $targets->all(),
        ]);
    }
}
