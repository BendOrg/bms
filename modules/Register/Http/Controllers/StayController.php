<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

/**
 * A resident's stay at another house. Living in their own home (owner, tenant, family) is not here:
 * that affects who owes work hours, so the Secretary changes it.
 */
class StayController extends Controller
{
    public const ROLES = ['visitor', 'house_sitter', 'other'];

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('edit-my-details');
        $person = $this->own($request);
        $today = $this->today();

        $data = $request->validate([
            'household_id' => ['required', 'integer', Rule::exists('households', 'id')->whereNull('withdrawn_at')],
            'role' => ['required', Rule::in(self::ROLES)],
            'expected_until' => ['required', 'date_format:Y-m-d', "after_or_equal:{$today}"],
        ], [
            'household_id.required' => 'Choose the house you are staying at.',
            'role.required' => 'Say how you are staying: visitor, house-sitter or other.',
            'role.in' => 'A stay is as a visitor, house-sitter or other. Changing how you live in your own home goes to the Admin Team.',
            'expected_until.required' => 'Say roughly when you expect to leave.',
            'expected_until.date_format' => 'Give the date as year-month-day.',
            'expected_until.after_or_equal' => 'The date you expect to leave cannot be before today.',
        ]);

        DB::transaction(function () use ($person, $data, $today) {
            $household = Household::current()->findOrFail($data['household_id']);
            $already = Occupancy::current()->where('contact_id', $person->id)->where('household_id', $household->id)
                ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))
                ->lockForUpdate()->exists();
            if ($already) {
                throw ValidationException::withMessages(['household_id' => 'You already live or stay at that house.']);
            }

            $stay = new Occupancy;
            $stay->contact_id = $person->id;
            $stay->household_id = $household->id;
            $stay->role = $data['role'];
            $stay->moved_in = $today;
            $stay->expected_until = $data['expected_until'];
            $stay->save();
        }, 3);

        return redirect('/me')->with('status', 'Your stay is recorded.');
    }

    public function leave(Request $request, int $occupancy): RedirectResponse
    {
        Gate::authorize('edit-my-details');
        $person = $this->own($request);
        $today = $this->today();

        DB::transaction(function () use ($person, $occupancy, $today) {
            $stay = Occupancy::current()->lockForUpdate()->findOrFail($occupancy);
            abort_unless($stay->contact_id === $person->id && in_array($stay->role, self::ROLES, true) && $stay->expected_until !== null, 403);
            abort_if($stay->moved_out !== null && $stay->moved_out->toDateString() <= $today, 404);

            // A stay raises no final account; the rule (ruling K) is the occupancy's own.
            $stay->endOn(max($today, $stay->moved_in->toDateString()), $today);
        }, 3);

        return redirect('/me')->with('status', 'Thank you. Your stay has ended.');
    }

    private function own(Request $request)
    {
        return $request->user();
    }

    private function today(): string
    {
        return now()->timezone('Australia/Sydney')->toDateString();
    }
}
