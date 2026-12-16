<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\FinalAccount;

/**
 * The final accounts raised when someone who lived on a lot long term moves out: the list for view-final-accounts,
 * and marking one done (with an optional note) for mark-final-accounts.
 */
class FinalAccountController extends Controller
{
    public function index(Request $request): View
    {
        $accounts = FinalAccount::current()
            ->with(['occupancy.contact', 'occupancy.household.lot', 'recipient'])
            ->orderByDesc('raised_on')
            ->orderByDesc('id')
            ->get();

        return view('register::final-accounts.index', [
            'canMark' => Gate::allows('mark-final-accounts'),
            'open' => $accounts->whereNull('done_on')->values(),
            'done' => $accounts->whereNotNull('done_on')->sortByDesc('done_on')->values(),
            'doers' => Contact::query()
                ->whereIn('id', $accounts->pluck('done_by')->filter()->unique())
                ->get()->keyBy('id'),
        ]);
    }

    public function done(Request $request, FinalAccount $finalAccount): RedirectResponse
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:1000']]);
        $note = trim((string) ($data['notes'] ?? ''));

        $marked = DB::transaction(function () use ($finalAccount, $note, $request) {
            $fresh = FinalAccount::current()->lockForUpdate()->find($finalAccount->id);
            if ($fresh === null || $fresh->done_on !== null) {
                return false;
            }

            $today = BendDate::todayString();
            $fresh->done_on = $today;
            $fresh->done_by = $request->user()->id;
            // The note from moving out stays; the done note goes under it, with the date.
            if ($note !== '') {
                $before = trim((string) $fresh->notes);
                $fresh->notes = $before === '' ? $note : $before."\n".$today.': '.$note;
            }
            $fresh->save();

            return true;
        }, 3);

        return redirect()->route('register.final-accounts.index')->with('status', $marked
            ? 'Marked as done.'
            : 'That final account was already done.');
    }
}
