<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\PolicySignature;

class HouseholdController extends Controller
{
    public function store(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);
        $data = $this->validated($request, $lot->id, null);

        $household = new Household;
        $household->lot_id = $lot->id;
        $household->fill($data);
        $household->save();

        return redirect("/register/lots/{$lot->id}")->with('status', "Household {$household->label} is added.");
    }

    public function edit(int $household)
    {
        Gate::authorize('edit-register');

        return view('register::households.edit', ['household' => Household::current()->with('lot')->findOrFail($household)]);
    }

    public function update(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
        $household = Household::current()->findOrFail($household);

        $household->fill($this->validated($request, $household->lot_id, $household));
        $household->save();

        return redirect("/register/lots/{$household->lot_id}")->with('status', "Household {$household->label} is saved.");
    }

    public function signature(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('record-signatures');
        $household = Household::current()->findOrFail($household);
        $today = now()->timezone('Australia/Sydney')->toDateString();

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

        $payer = $household->billRecipient();
        if ($payer === null) {
            throw ValidationException::withMessages(['policy_version_id' => 'Nobody living here receives the household bills, so nobody can sign yet.']);
        }

        $title = $version->policy->title;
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

        return redirect("/register/lots/{$household->lot_id}")->with('status', "The {$title} v{$version->number} is recorded for {$household->label}, signed by {$payer->contact->name}.");
    }

    public function infoPack(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
        $household = Household::current()->findOrFail($household);

        $data = $request->validate(['info_pack_given_on' => ['required', 'date_format:Y-m-d']], [
            'info_pack_given_on.required' => 'Give the date as year-month-day.',
            'info_pack_given_on.date_format' => 'Give the date as year-month-day.',
        ]);

        // Each date is a row of its own, withdrawn with a reason if wrong; a recorded date is never overwritten.
        $row = new ElectricityAgreement(['household_id' => $household->id]);
        $row->info_pack_given_on = $data['info_pack_given_on'];
        $row->save();

        return redirect("/register/lots/{$household->lot_id}")->with('status', "The information pack is recorded as given to {$household->label}.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, int $lotId, ?Household $household): array
    {
        $workHoursOn = app(ModuleRegistry::class)->isOn('workhours');
        $rules = [
            'label' => ['required', 'string', 'max:60', Rule::unique('households', 'label')
                ->where('lot_id', $lotId)->whereNull('withdrawn_at')->ignore($household?->id)],
            'pays_electricity' => ['nullable', 'boolean'],
        ] + ($workHoursOn ? ['does_work_hours' => ['nullable', 'boolean']] : []);
        $data = $request->validate($rules, [
            'label.required' => 'Give the household a label, such as the house number or 4a.',
            'label.unique' => 'This lot already has a household with that label.',
        ]);

        $values = [
            'label' => trim($data['label']),
            'pays_electricity' => $request->boolean('pays_electricity'),
        ];
        // While work hours is off the stored value stays as it is; nothing is written for it.
        if ($workHoursOn) {
            $values['does_work_hours'] = $request->boolean('does_work_hours');
        }

        return $values;
    }
}
