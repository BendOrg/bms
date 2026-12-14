<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\OwnerChange;
use Modules\Register\Register\Agencies;

/**
 * An agency's own details: name, contact person, service address, phone and email. Officers change any
 * agency; an owner changes one only when every current link to it is on a lot they own. The old and new
 * values are in the audit trail's entry for the contact.
 */
class AgencyController extends Controller
{
    public const OTHER_LOTS = 'Other lots use this agency. Ask the Admin Team to change its details.';

    public function __construct(private readonly Agencies $agencies) {}

    /** Back to the lot named in the form ("lot"), else to the agency's contact page. */
    public function update(Request $request, int $contact): RedirectResponse
    {
        Gate::authorize('edit-register');
        // Only an agency on the list: a lot-owning organisation is changed on its contact page.
        $agency = $this->agencies->listed($contact);
        abort_if($agency === null, 404);

        $data = $request->validate($this->agencies->fieldRules(), $this->agencies->messages());
        DB::transaction(fn () => $this->agencies->update($agency, $data), 3);

        $lot = Lot::current()->find((int) $request->input('lot'));

        return redirect($lot === null ? "/contacts/{$agency->id}" : "/register/lots/{$lot->id}")
            ->with('status', "{$agency->organisation_name}'s details are saved.");
    }

    public function updateForOwner(Request $request, int $lot, int $contact): RedirectResponse
    {
        $lot = Lot::query()->findOrFail($lot);
        Gate::authorize('manage-tenancies-on', $lot);
        abort_unless(Lot::current()->whereKey($lot->id)->exists(), 404);
        $owner = Auth::user();
        abort_unless($owner instanceof Contact, 403);
        $agency = $this->agencies->listed($contact);
        // Only an agency acting for this lot, so the change is recorded against a lot it acts for.
        abort_if($agency === null || ! $this->agencies->actsFor($agency, $lot), 404);
        abort_unless($this->agencies->ownerMayEdit($agency, $owner), 403, self::OTHER_LOTS);

        $data = $request->validate($this->agencies->fieldRules(), $this->agencies->messages());
        DB::transaction(function () use ($agency, $data, $lot, $owner) {
            $this->agencies->update($agency, $data);
            OwnerChange::record($lot, $owner, 'edited_agency', null, $agency);
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', "{$agency->organisation_name}'s details are saved.");
    }
}
