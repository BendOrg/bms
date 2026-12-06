<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ChangeRequest;

/** The Secretary's list of corrections residents asked for. */
class CorrectionController extends Controller
{
    public function index()
    {
        Gate::authorize('edit-register');

        $requests = ChangeRequest::current()->with('contact')->orderByDesc('created_at')->orderByDesc('id')->get();

        return view('register::corrections.index', [
            'open' => $requests->whereNull('done_on')->values(),
            'done' => $requests->whereNotNull('done_on')->sortByDesc('done_on')->values(),
            'doers' => Contact::query()->whereIn('id', $requests->pluck('done_by')->filter()->unique())->get()->keyBy('id'),
        ]);
    }

    public function done(Request $request, int $changeRequest)
    {
        Gate::authorize('edit-register');

        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $note = trim((string) ($data['note'] ?? ''));

        $marked = DB::transaction(function () use ($changeRequest, $note, $request) {
            $fresh = ChangeRequest::current()->lockForUpdate()->findOrFail($changeRequest);
            if ($fresh->done_on !== null) {
                return false;
            }

            $fresh->done_on = now()->timezone('Australia/Sydney')->toDateString();
            $fresh->done_by = $request->user()->id;
            $fresh->done_note = $note === '' ? null : $note;
            $fresh->save();

            return true;
        }, 3);

        return redirect('/register/corrections')->with('status', $marked ? 'Marked as done.' : 'That correction was already done.');
    }
}
