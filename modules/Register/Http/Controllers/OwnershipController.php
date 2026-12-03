<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;

class OwnershipController extends Controller
{
    public function create(int $lot)
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        return view('register::ownership.create', [
            'lot' => $lot,
            'owners' => LotOwner::current()->where('lot_id', $lot->id)->whereNull('owned_to')->with(['person', 'organisation'])->get(),
            'people' => Person::current()->orderBy('last_name')->orderBy('first_name')->get(),
            'organisations' => Organisation::current()->orderBy('name')->get(),
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
        ]);
    }

    /** A new owner from a date; the current ownership ends that day, as a move-out does. */
    public function store(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        $latestStart = LotOwner::current()->where('lot_id', $lot->id)->max('owned_from');
        $currentPerson = Rule::exists('people', 'id')->whereNull('withdrawn_at');

        $data = $request->validate([
            'owner_kind' => ['required', Rule::in(['person', 'organisation'])],
            'person_id' => ['required_if:owner_kind,person', 'nullable', $currentPerson],
            'organisation_id' => ['nullable', Rule::exists('organisations', 'id')->whereNull('withdrawn_at')],
            'organisation_name' => ['nullable', 'string', 'max:120'],
            'contact_person_id' => ['nullable', $currentPerson],
            'owned_from' => array_filter(['required', 'date_format:Y-m-d', $latestStart ? "after_or_equal:{$latestStart}" : null]),
        ], [
            'owner_kind.required' => 'Say whether the new owner is a person or an organisation.',
            'person_id.required_if' => 'Choose the new owner.',
            'owned_from.required' => 'Give the date they became owner as year-month-day.',
            'owned_from.date_format' => 'Give the date they became owner as year-month-day.',
            'owned_from.after_or_equal' => 'The new owner cannot start before the current ownership began ('.($latestStart ? date('j M Y', strtotime($latestStart)) : '').').',
        ]);

        if ($data['owner_kind'] === 'organisation' && empty($data['organisation_id']) && trim((string) ($data['organisation_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['organisation_name' => 'Choose the organisation, or type its name.']);
        }

        DB::transaction(function () use ($data, $lot) {
            // Whoever owns now stops owning on the new start date.
            $open = LotOwner::current()->where('lot_id', $lot->id)
                ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $data['owned_from']))
                ->lockForUpdate()->get();
            foreach ($open as $owner) {
                $owner->owned_to = $data['owned_from'];
                $owner->save();
            }

            $new = new LotOwner;
            $new->lot_id = $lot->id;
            $new->owned_from = $data['owned_from'];

            if ($data['owner_kind'] === 'person') {
                $new->person_id = $data['person_id'];
            } else {
                $organisationId = $data['organisation_id'] ?? null;
                if (empty($organisationId)) {
                    $organisation = new Organisation;
                    $organisation->name = trim($data['organisation_name']);
                    $organisation->contact_person_id = $data['contact_person_id'] ?: null;
                    $organisation->save();
                    $organisationId = $organisation->id;
                }
                $new->organisation_id = $organisationId;
            }
            $new->save();
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', 'The new owner is recorded. The earlier ownership ended on the same day.');
    }
}
