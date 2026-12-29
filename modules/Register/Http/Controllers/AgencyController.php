<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Http\Middleware\LotOwnerControls;
use Modules\Register\Models\Lot;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\OwnerLookup;

/**
 * An agency's own details: name, contact person, service address, phone and email. Officers change any
 * agency; an owner changes one only as Agencies::ownerMayEdit() allows. The old and new
 * values are in the audit trail's entry for the contact.
 */
class AgencyController extends Controller
{
    public function __construct(private readonly Agencies $agencies, private readonly OwnerLookup $lookup) {}

    /** Back to the lot named in the form ("lot"), else to the agency's contact page. */
    public function update(Request $request, int $contact): RedirectResponse
    {
        // Only an agency on the list: a lot-owning organisation is changed on its contact page.
        $agency = $this->agencies->listed($contact);
        abort_if($agency === null, 404);

        $data = $request->validate($this->agencies->fieldRules(), $this->agencies->messages());
        DB::transaction(fn () => $this->agencies->update($agency, $data), 3);

        $lot = Lot::current()->find((int) $request->input('lot'));

        return redirect($lot === null ? route('register.contacts.show', $agency->id) : route('register.lots.show', $lot->id))
            ->with('status', "{$agency->organisation_name}'s details are saved.");
    }

    /** The route has checked the owner's right to the lot (LotOwnerControls). */
    public function updateForOwner(Request $request, Lot $lot, int $contact): RedirectResponse
    {
        $owner = LotOwnerControls::owner();
        $agency = $this->agencies->listed($contact);
        // Only an agency acting for this lot, so the change is recorded against a lot it acts for.
        abort_if($agency === null || ! $this->agencies->actsFor($agency, $lot), 404);
        abort_unless($this->agencies->ownerMayEdit($agency, $owner), 403, Agencies::OTHER_LOTS);

        $this->lookup->countAgencyEmail($owner, $request->input('agency_email'), has: $agency->email);
        $data = $request->validate($this->agencies->fieldRules(), $this->agencies->messages());
        DB::transaction(function () use ($agency, $data, $lot, $owner) {
            $this->agencies->update($agency, $data);
            OwnerChange::record($lot, $owner, 'edited_agency', null, $agency);
        }, 3);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "{$agency->organisation_name}'s details are saved.");
    }
}
