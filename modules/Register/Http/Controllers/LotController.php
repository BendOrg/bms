<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Occupancy\Withdrawals;
use Modules\Register\Pages\LotPage;

/**
 * One lot's page, for officers and auditors, its history too. A resident or owner sees the current and upcoming
 * records of their lots on My details, where this page's address leads them. Adding and editing a lot need edit-register.
 */
class LotController extends Controller
{
    public function __construct(private readonly Withdrawals $withdrawals) {}

    public function show(Request $request, int $lot, LotPage $page): View|RedirectResponse
    {
        $lot = Lot::current()->findOrFail($lot);
        Gate::authorize('see-lot', $lot);

        // Whoever does not see the register finds their own lots on My details (#474). The browser keeps a #stay-12
        // of the address, as the one followed here names none; the message of a save goes along.
        if (Gate::denies('view-register')) {
            Session::reflash();

            return redirect()->route('register.me');
        }

        return view('register::lots.show', $page->data($lot, $request->user()));
    }

    public function create(): View
    {
        return view('register::lots.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $label = $data['household_label'];
        unset($data['household_label']);

        // Every lot has at least one household; an empty lot is one whose household has nobody living in it.
        $lot = DB::transaction(function () use ($data, $label) {
            $lot = new Lot;
            $lot->fill($data);
            $lot->save();

            $household = new Household;
            $household->lot_id = $lot->id;
            $household->label = trim($label);
            $household->save();

            return $lot;
        });

        return redirect()->route('register.lots.show', $lot->id)->with('status', "Lot {$lot->lot_no} is added, with its household.");
    }

    public function edit(int $lot): View
    {
        $lot = Lot::current()->findOrFail($lot);

        return view('register::lots.edit', ['lot' => $lot, 'blockers' => $this->withdrawals->lotBlockers($lot)]);
    }

    public function update(Request $request, int $lot): RedirectResponse
    {
        $lot = Lot::current()->findOrFail($lot);

        // An instance save, so the audit entry keeps the before and after.
        $lot->fill($this->validated($request, $lot));
        $lot->save();

        return redirect()->route('register.lots.show', $lot->id)->with('status', "Lot {$lot->lot_no} is saved.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Lot $lot): array
    {
        $data = $request->validate([
            'lot_no' => ['required', 'string', 'max:20', Rule::unique('lots', 'lot_no')->whereNull('withdrawn_at')->ignore($lot?->id)],
            'unit_entitlement' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'households_count' => ['required', 'integer', 'min:1', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // A new lot comes with its first household: every lot has at least one.
            ...($lot === null ? ['household_label' => ['required', 'string', 'max:60']] : []),
        ], [
            'lot_no.required' => 'Give the lot number.',
            'lot_no.unique' => 'Another lot already has that number.',
            'unit_entitlement.required' => 'Give the unit entitlement as a number.',
            'unit_entitlement.numeric' => 'Give the unit entitlement as a number.',
            'households_count.required' => 'Give how many households are registered.',
            'households_count.min' => 'A lot has at least one household. An empty lot is one whose household has nobody living in it.',
            'household_label.required' => 'Give the first household a label, such as the house number or 4a.',
        ]);

        $data['lot_no'] = trim($data['lot_no']);
        // Written as the database holds it, so an unchanged value is not seen as a change.
        $data['unit_entitlement'] = number_format((float) $data['unit_entitlement'], 2, '.', '');
        $data['households_count'] = (int) $data['households_count'];
        $notes = trim((string) ($data['notes'] ?? ''));
        $data['notes'] = $notes === '' ? null : $notes;

        return $data;
    }
}
