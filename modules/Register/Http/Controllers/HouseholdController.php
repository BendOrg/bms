<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;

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

    public function agreement(Request $request, int $household): RedirectResponse
    {
        Gate::authorize('edit-register');
        $household = Household::current()->findOrFail($household);

        $data = $request->validate([
            'version' => ['required', 'string', 'max:20'],
            'signed_on' => ['required', 'date_format:Y-m-d'],
            'info_pack_given_on' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'version.required' => 'Give the version of the Electricity Agreement.',
            'signed_on.required' => 'Give the date it was signed as year-month-day.',
            'signed_on.date_format' => 'Give the date it was signed as year-month-day.',
            'info_pack_given_on.date_format' => 'Give the date as year-month-day.',
        ]);

        $payer = $household->billRecipient();
        if ($payer === null) {
            throw ValidationException::withMessages(['version' => 'Nobody living here receives the household bills, so nobody can sign the Electricity Agreement yet.']);
        }

        $agreement = new ElectricityAgreement;
        $agreement->household_id = $household->id;
        $agreement->contact_id = $payer->contact_id;
        $agreement->version = trim($data['version']);
        $agreement->signed_on = $data['signed_on'];
        $agreement->info_pack_given_on = ($data['info_pack_given_on'] ?? '') === '' ? null : $data['info_pack_given_on'];
        $agreement->save();

        return redirect("/register/lots/{$household->lot_id}")->with('status', "Electricity Agreement v{$agreement->version} is recorded for {$household->label}, signed by {$payer->contact->name}.");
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
