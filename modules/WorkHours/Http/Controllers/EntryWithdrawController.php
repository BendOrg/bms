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

        return redirect('/work-hours/record')->with('status', 'The entry is withdrawn. It stays on the list, marked withdrawn.');
    }
}
