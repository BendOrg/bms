<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Http\Requests\StoreOrgDealRequest;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OrgDeals;

/** An organisation's work hours deal, recorded and withdrawn on its contact page (#412). The rules are OrgDeals'. */
class OrgDealController extends Controller
{
    public function store(StoreOrgDealRequest $request, OrgDeals $deals): RedirectResponse
    {
        $data = $request->validated();
        $organisation = Contact::query()->findOrFail((int) $data['contact_id']);

        $deals->add(
            $this->viewer(), $organisation, CarbonImmutable::parse($data['from_date'])->startOfDay(),
            OrgArrangement::from($data['arrangement']), $data['decision_ref'], $data['notes'] ?? null,
        );

        return redirect()->route('register.contacts.show', $organisation->id)->with('status', 'The change to the work hours deal is recorded.');
    }

    public function withdraw(Request $request, int $deal, OrgDeals $deals): RedirectResponse
    {
        Gate::authorize('manage-wh-org-deals');
        $row = OrgDeal::query()->findOrFail($deal);

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:255']],
            ['reason.required' => 'Give a reason for withdrawing the deal.'],
        );
        $deals->withdraw($this->viewer(), $row, $data['reason']);

        return redirect()->route('register.contacts.show', $row->contact_id)->with('status', 'The change to the work hours deal is withdrawn.');
    }

    private function viewer(): Contact
    {
        $user = Auth::user();
        assert($user instanceof Contact);

        return $user;
    }
}
