<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\BilledPeriods;

class EntryWithdrawController extends Controller
{
    public function __invoke(Request $request, Entry $entry, BilledPeriods $billed): RedirectResponse
    {
        Gate::authorize('withdraw-entry', $entry);

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the entry is withdrawn.'],
        );

        $bill = $billed->billedForEntry($entry);
        if ($bill !== null) {
            $billed->refuse($bill, 'entry', 'Withdrawing this entry');
        }

        $entry->withdraw(trim($data['reason']));

        // The possible-doubles page, a paper sheet's page and My hours send their own address to come back to; nothing else is followed.
        $back = $request->input('back');
        $to = is_string($back) && preg_match('#^/work-hours(/periods/\d{4}-\d{2}-\d{2}/doubles|/paper/\d+|\?person=\d+)?\z#', $back) ? $back : route('wh.record', [], false);

        return redirect($to)->with('status', 'The entry is withdrawn. It stays on the list, marked withdrawn.');
    }
}
