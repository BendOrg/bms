<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\WorkHours\Board\BoardJobs;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Obligations\BilledPeriods;

class EntryWithdrawController extends Controller
{
    public function __invoke(Request $request, Entry $entry, BilledPeriods $billed, BoardJobs $board): RedirectResponse
    {
        Gate::authorize('withdraw-entry', $entry);

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Say why the entry is withdrawn.'],
        );

        $isClaim = $entry->task()->where('is_board', true)->exists();
        if ($isClaim) {
            // A claim on a board job gives the job back with it (#462).
            $board->takeBack($request->user(), $entry, trim($data['reason']));
        } else {
            $bill = $billed->billedForEntry($entry);
            if ($bill !== null) {
                $billed->refuse($bill, 'entry', 'Withdrawing this entry');
            }
            $entry->withdraw(trim($data['reason']));
        }

        // The possible-doubles page, a paper sheet's page and My hours send their own address to come back to; nothing else is followed.
        $back = $request->input('back');
        $to = is_string($back) && preg_match('#^/work-hours(/periods/\d{4}-\d{2}-\d{2}/doubles|/paper/\d+|/board(?:/mine)?|\?person=\d+)?\z#', $back) ? $back : route('wh.record', [], false);

        return redirect($to)->with('status', $isClaim
            ? 'The hours are withdrawn, and the job is back with the person who took it.'
            : 'The entry is withdrawn. It stays on the list, marked withdrawn.');
    }
}
