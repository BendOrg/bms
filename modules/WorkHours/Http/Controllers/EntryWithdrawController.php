<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Models\Entry;

class EntryWithdrawController extends Controller
{
    public function __invoke(Request $request, Entry $entry)
    {
        Gate::authorize('withdraw-entry', $entry);

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the entry is withdrawn.'],
        );

        $entry->withdraw(trim($data['reason']));

        // The possible-doubles page and a paper sheet's page send their own address to come back to; nothing else is followed.
        $back = $request->input('back');
        $to = is_string($back) && preg_match('#^/work-hours/(periods/\d{4}-\d{2}-\d{2}/doubles|paper/\d+)\z#', $back) ? $back : '/work-hours/record';

        return redirect($to)->with('status', 'The entry is withdrawn. It stays on the list, marked withdrawn.');
    }
}
