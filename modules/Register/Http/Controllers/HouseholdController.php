<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\Withdrawals;

/**
 * A lot's households: adding one, editing its label, and the date its electricity info pack was given
 * (edit-register), and recording a signature of a policy version for it (record-signatures).
 */
class HouseholdController extends Controller
{
    public function __construct(private readonly Withdrawals $withdrawals) {}

    public function store(Request $request, int $lot): RedirectResponse
    {
        $lot = Lot::current()->findOrFail($lot);
        $data = $this->validated($request, $lot->id, null);

        // The lot is locked before the label is checked again, so two at once cannot both add the label (#193).
        $household = DB::transaction(function () use ($lot, $data) {
            Lot::current()->lockForUpdate()->findOrFail($lot->id);
            $this->refuseTakenLabel($lot->id, $data['label'], null);

            $household = new Household;
            $household->lot_id = $lot->id;
            $household->fill($data);
            $household->save();

            return $household;
        }, 3);

        return redirect()->route('register.lots.show', $lot->id)->with('status', "Household {$household->label} is added.");
    }

    public function edit(int $household): View
    {
        $household = Household::current()->with('lot')->findOrFail($household);

        return view('register::households.edit', ['household' => $household, 'blockers' => $this->withdrawals->householdBlockers($household)]);
    }

    public function update(Request $request, int $household): RedirectResponse
    {
        $household = Household::current()->findOrFail($household);
        $data = $this->validated($request, $household->lot_id, $household);

        $household = DB::transaction(function () use ($household, $data) {
            Lot::query()->lockForUpdate()->findOrFail($household->lot_id);
            $fresh = Household::current()->lockForUpdate()->findOrFail($household->id);
            $this->refuseTakenLabel($fresh->lot_id, $data['label'], $fresh->id);
            $fresh->fill($data);
            $fresh->save();

            return $fresh;
        }, 3);

        return redirect()->route('register.lots.show', $household->lot_id)->with('status', "Household {$household->label} is saved.");
    }

    public function signature(Request $request, int $household): RedirectResponse
    {
        $household = Household::current()->findOrFail($household);
        $today = BendDate::todayString();

        $data = $request->validate([
            'policy_version_id' => ['required', 'integer'],
            'signed_on' => ['required', 'date_format:Y-m-d', "before_or_equal:{$today}"],
        ], [
            'policy_version_id.required' => 'Choose which version was signed.',
            'policy_version_id.integer' => 'Choose which version was signed.',
            'signed_on.required' => 'Give the date it was signed as year-month-day.',
            'signed_on.date_format' => 'Give the date it was signed as year-month-day.',
            'signed_on.before_or_equal' => "The signing date cannot be after today ({$today}).",
        ]);

        $version = PolicyVersion::query()->with('policy')->whereKey($data['policy_version_id'])
            ->where('status', PolicyVersion::ACCEPTED)
            ->whereIn('policy_id', Policy::query()->where('signed_by', 'invoice_recipients')->select('id'))
            ->first();
        if ($version === null) {
            throw ValidationException::withMessages(['policy_version_id' => 'Choose an accepted version from the list.']);
        }

        $title = $version->policy->title;

        // The household is locked before the check, so a double click cannot record the signature twice (#193).
        $payer = DB::transaction(function () use ($household, $version, $data, $title) {
            $household = Household::current()->lockForUpdate()->findOrFail($household->id);
            $payer = $household->billRecipient();
            if ($payer === null) {
                throw ValidationException::withMessages(['policy_version_id' => 'Nobody living here receives the household bills, so nobody can sign yet.']);
            }

            $already = PolicySignature::current()->where('policy_version_id', $version->id)
                ->where('contact_id', $payer->contact_id)->where('household_id', $household->id)->exists();
            if ($already) {
                throw ValidationException::withMessages(['policy_version_id' => "{$payer->contact->name} has already signed version {$version->number} of the {$title} for this household."]);
            }

            $signature = new PolicySignature;
            $signature->policy_version_id = $version->id;
            $signature->contact_id = $payer->contact_id;
            $signature->household_id = $household->id;
            $signature->signed_on = $data['signed_on'];
            $signature->recorded_by = Auth::id();
            $signature->save();

            return $payer;
        }, 3);

        return redirect()->route('register.lots.show', $household->lot_id)->with('status', "The {$title} v{$version->number} is recorded for {$household->label}, signed by {$payer->contact->name}.");
    }

    public function infoPack(Request $request, int $household): RedirectResponse
    {
        $household = Household::current()->findOrFail($household);

        $data = $request->validate(['info_pack_given_on' => ['required', 'date_format:Y-m-d']], [
            'info_pack_given_on.required' => 'Give the date as year-month-day.',
            'info_pack_given_on.date_format' => 'Give the date as year-month-day.',
        ]);

        // Each date is a row of its own, withdrawn with a reason if wrong; a recorded date is never overwritten.
        $row = new ElectricityAgreement;
        $row->household_id = $household->id;
        $row->info_pack_given_on = $data['info_pack_given_on'];
        $row->save();

        return redirect()->route('register.lots.show', $household->lot_id)->with('status', "The information pack is recorded as given to {$household->label}.");
    }

    /** Run with the lot locked: the check of the validation rule again, now that no other save can slip in. */
    private function refuseTakenLabel(int $lotId, string $label, ?int $ignore): void
    {
        $taken = Household::current()->where('lot_id', $lotId)->where('label', $label)
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['label' => 'This lot already has a household with that label.']);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, int $lotId, ?Household $household): array
    {
        $rules = [
            'label' => ['required', 'string', 'max:60', Rule::unique('households', 'label')
                ->where('lot_id', $lotId)->whereNull('withdrawn_at')->ignore($household?->id)],
            'pays_electricity' => ['nullable', 'boolean'],
        ];
        $data = $request->validate($rules, [
            'label.required' => 'Give the household a label, such as the house number or 4a.',
            'label.unique' => 'This lot already has a household with that label.',
        ]);

        // There is no does_work_hours here: hours belong to people, and only a person is exempted (ruling of
        // 16 Dec 2026). The column stays, unused.
        return [
            'label' => trim($data['label']),
            'pays_electricity' => $request->boolean('pays_electricity'),
        ];
    }
}
