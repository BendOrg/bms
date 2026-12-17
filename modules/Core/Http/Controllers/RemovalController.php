<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Pages\PersonPages;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;

/**
 * The screens of "remove my data" (#76): asking (a person, their carer, or an officer recording an email
 * or paper request), preparing, confirming, the Finance Team's "bills settled" statement, withdrawing, and
 * the list of requests. Removals does the work and checks the abilities; the 403 and 422 come from it.
 */
class RemovalController extends Controller
{
    public function index(PersonalDataRegistry $registry, PersonPages $pages): View
    {
        Gate::authorize('view-removals');

        // Which waiting requests need Finance Team's statement, a first time or again (one made before a
        // period they were in closed, or before their final account was done, no longer counts). Only the
        // waiting ones are asked, and they are shown first, on every page, so the Finance Team sees them at
        // once; then every other request, newest first, fifty to a page (#178).
        $needing = RemovalRequest::query()->with('contact')->where('status', RemovalRequest::WAITING)->orderByDesc('id')->get()
            ->filter(fn (RemovalRequest $r) => $registry->needsBillsStatement($r->contact, $r->bills_settled_at))->values();
        $others = RemovalRequest::query()->with('contact')->whereNotIn('id', $needing->pluck('id'))->orderByDesc('id')->paginate(50);

        $requests = $needing->concat($others->getCollection());

        return view('core::removals.index', [
            'requests' => $requests,
            // Each person's page, where the register draws one.
            'personPages' => $requests->mapWithKeys(fn (RemovalRequest $r) => [$r->contact_id => $pages->contact($r->contact_id)])->all(),
            'pages' => $others,
            'needsStatement' => array_fill_keys($needing->pluck('id')->all(), true),
            'canSettle' => Gate::allows('confirm-bills-settled'),
        ]);
    }

    /** The viewer asks for their own data to be removed. */
    public function askSelf(Request $request, Removals $removals): RedirectResponse
    {
        // Asking for oneself needs no ability, and is always "on the page".
        return $this->ask($request, $removals, $request->user(), false);
    }

    /** A carer for the person they look after, or an officer recording a request made by email or on paper. */
    public function askFor(Request $request, Removals $removals, int $contact): RedirectResponse
    {
        $person = Contact::query()->whereNull('removed_at')->findOrFail($contact);
        // A withdrawn contact is open to officers only, as on the contact's page.
        abort_if($person->withdrawn_at !== null && ! Gate::allows('remove-personal-data'), 404);

        return $this->ask($request, $removals, $person, true);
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
        // Who may, before what they sent: the service checks the same again.
        Gate::authorize('confirm-bills-settled');
        $removals->billsSettled($r, $request->user(), $this->validReason($request, 'Say where the bills were settled, for example the accounts reference.', 'bills_note', 500));

        return back()->with('status', "Removal request #{$r->id}: the bills are settled.");
    }

    public function withdraw(Request $request, Removals $removals, int $removal): RedirectResponse
    {
        $r = RemovalRequest::query()->findOrFail($removal);
        abort_unless(Removals::mayWithdraw($r, $request->user()), 403);
        $removals->withdraw($r, $request->user(), $this->validReason($request, 'Give a reason for withdrawing the request.', max: 255));

        return back()->with('status', "Removal request #{$r->id} is withdrawn.");
    }

    /** Removals::ask lets only the person, a current carer or an officer ask. */
    private function ask(Request $request, Removals $removals, Contact $person, bool $forOthers): RedirectResponse
    {
        $viewer = $request->user();

        $how = 'on_page';
        if ($forOthers && Gate::allows('remove-personal-data') && in_array($request->input('asked_how'), ['email', 'paper'], true)) {
            $how = $request->input('asked_how');
        }
        $r = $removals->ask($person, $viewer, $how);

        return back()->with('status', "The request is recorded as number {$r->id}. An officer will deal with it.");
    }
}
