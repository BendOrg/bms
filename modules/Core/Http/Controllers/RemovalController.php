<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;

/**
 * The screens of "remove my data" (#76): asking (a person, their carer, or an officer recording an email
 * or paper request), preparing, confirming, the Finance Team's "bills settled" statement, withdrawing, and
 * the list of requests. Removals does the work and checks the abilities; the 403 and 422 come from it.
 */
class RemovalController extends Controller
{
    public function index(): View
    {
        Gate::authorize('view-removals');

        // Requests waiting for their bills first, so the Finance Team sees them at once; then the newest.
        $requests = RemovalRequest::query()->with('contact')
            ->orderByRaw("CASE WHEN status = 'waiting' AND bills_settled_at IS NULL THEN 0 ELSE 1 END")
            ->orderByDesc('id')->get();

        return view('core::removals.index', [
            'requests' => $requests,
            'canSettle' => Gate::allows('confirm-bills-settled'),
        ]);
    }

    /** The viewer asks for their own data to be removed. */
    public function askSelf(Request $request, Removals $removals): RedirectResponse
    {
        return $this->ask($request, $removals, $request->user());
    }

    /** A carer for the person they look after, or an officer recording a request made by email or on paper. */
    public function askFor(Request $request, Removals $removals, int $contact): RedirectResponse
    {
        return $this->ask($request, $removals, Contact::current()->findOrFail($contact));
    }

    public function prepare(Request $request, Removals $removals, int $removal): RedirectResponse
    {
        $r = RemovalRequest::query()->findOrFail($removal);
        $removals->prepare($r, $request->user());

        return back()->with('status', "Removal request #{$r->id} is prepared. A different officer confirms it.");
    }

    public function confirm(Request $request, Removals $removals, int $removal): RedirectResponse
    {
        $r = RemovalRequest::query()->findOrFail($removal);
        $removals->confirm($r, $request->user());

        return back()->with('status', "Removal request #{$r->id} is {$r->status}.");
    }

    public function billsSettled(Request $request, Removals $removals, int $removal): RedirectResponse
    {
        $r = RemovalRequest::query()->findOrFail($removal);
        $removals->billsSettled($r, $request->user(), (string) $request->input('bills_note', ''));

        return back()->with('status', "Removal request #{$r->id}: the bills are settled.");
    }

    public function withdraw(Request $request, Removals $removals, int $removal): RedirectResponse
    {
        $r = RemovalRequest::query()->findOrFail($removal);
        $removals->withdraw($r, $request->user(), (string) $request->input('reason', ''));

        return back()->with('status', "Removal request #{$r->id} is withdrawn.");
    }

    /**
     * What the removal section of a contact's page shows: the open request, what stops it now, and what
     * is wiped at once and what waits. Null when the viewer may not act on removals.
     *
     * @return array<string, mixed>|null
     */
    public static function panel(Contact $person, Contact $viewer): ?array
    {
        if (! Gate::forUser($viewer)->allows('remove-personal-data')) {
            return null;
        }
        $registry = app(PersonalDataRegistry::class);
        $request = RemovalRequest::query()->where('contact_id', $person->id)->whereIn('status', RemovalRequest::OPEN)->first();
        $everOnRoll = $registry->onRoll($person) || $registry->leftRollOn($person) !== null;

        return [
            'request' => $request,
            'blockers' => $registry->blockers($person),
            'waits' => $everOnRoll || $registry->hadBills($person),
            'canConfirm' => $request !== null && $request->status === RemovalRequest::PREPARED && (int) $request->prepared_by !== $viewer->id,
        ];
    }

    private function ask(Request $request, Removals $removals, Contact $person): RedirectResponse
    {
        $viewer = $request->user();
        // The auditor reads and never changes, so does not ask either; an officer may record a request.
        abort_unless(Gate::allows('remove-personal-data') || $viewer->isLeavingUser() || Gate::allows('edit-my-details'), 403);

        $how = 'on_page';
        if (Gate::allows('remove-personal-data') && in_array($request->input('asked_how'), ['email', 'paper'], true)) {
            $how = $request->input('asked_how');
        }
        $r = $removals->ask($person, $viewer, $how);

        return back()->with('status', "The request is recorded as number {$r->id}. An officer will deal with it.");
    }
}
