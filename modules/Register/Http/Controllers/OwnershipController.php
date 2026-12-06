<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Organisation;

class OwnershipController extends Controller
{
    public function create(int $lot)
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        return view('register::ownership.create', [
            'lot' => $lot,
            'owners' => LotOwner::current()->where('lot_id', $lot->id)->whereNull('owned_to')->with(['contact', 'organisation'])->get(),
            'people' => Contact::current()->orderBy('last_name')->orderBy('first_name')->get(),
            'organisations' => Organisation::current()->orderBy('name')->get(),
            'today' => now()->timezone('Australia/Sydney')->toDateString(),
        ]);
    }

    /** A new owner from a date; the current ownership ends that day, as a move-out does. */
    public function store(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        $currentPerson = Rule::exists('contacts', 'id')->whereNull('withdrawn_at');

        $data = $request->validate([
            'mode' => ['required', Rule::in(['replace', 'add'])],
            'owner_kind' => ['required', Rule::in(['person', 'organisation'])],
            'contact_id' => ['required_if:owner_kind,person', 'nullable', $currentPerson],
            'organisation_id' => ['nullable', Rule::exists('organisations', 'id')->whereNull('withdrawn_at')],
            'organisation_name' => ['nullable', 'string', 'max:120'],
            'organisation_contact_id' => ['nullable', $currentPerson],
            'owned_from' => ['required', 'date_format:Y-m-d'],
        ], [
            'mode.required' => 'Say whether the new owner replaces the current owners or is also an owner.',
            'owner_kind.required' => 'Say whether the new owner is a person or an organisation.',
            'contact_id.required_if' => 'Choose the new owner.',
            'owned_from.required' => 'Give the date they became owner as year-month-day.',
            'owned_from.date_format' => 'Give the date they became owner as year-month-day.',
        ]);

        if ($data['owner_kind'] === 'organisation' && empty($data['organisation_id']) && trim((string) ($data['organisation_name'] ?? '')) === '') {
            throw ValidationException::withMessages(['organisation_name' => 'Choose the organisation, or type its name.']);
        }

        DB::transaction(function () use ($data, $lot) {
            $open = LotOwner::current()->where('lot_id', $lot->id)
                ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $data['owned_from']))
                ->lockForUpdate()->get();

            // Already an owner on that day: not added twice.
            $already = $open->first(fn (LotOwner $o) => $data['owner_kind'] === 'person'
                ? $o->contact_id !== null && (int) $o->contact_id === (int) $data['contact_id']
                : ! empty($data['organisation_id']) && (int) $o->organisation_id === (int) $data['organisation_id']);
            if ($already !== null) {
                throw ValidationException::withMessages(['owner_kind' => 'They are already an owner of this lot.']);
            }

            if ($data['mode'] === 'replace') {
                $latestStart = $open->max(fn (LotOwner $o) => $o->owned_from->toDateString());
                if ($latestStart !== null && $data['owned_from'] < $latestStart) {
                    throw ValidationException::withMessages(['owned_from' => 'The new owner cannot start before the current ownership began ('.date('j M Y', strtotime($latestStart)).').']);
                }
                // Whoever owns now stops owning on the new start date.
                foreach ($open as $owner) {
                    $owner->owned_to = $data['owned_from'];
                    $owner->save();
                }
            }

            $new = new LotOwner;
            $new->lot_id = $lot->id;
            $new->owned_from = $data['owned_from'];

            if ($data['owner_kind'] === 'person') {
                $new->contact_id = $data['contact_id'];
            } else {
                $organisationId = $data['organisation_id'] ?? null;
                if (empty($organisationId)) {
                    $organisation = new Organisation;
                    $organisation->name = trim($data['organisation_name']);
                    $organisation->contact_id = ($data['organisation_contact_id'] ?? null) ?: null;
                    $organisation->save();
                    $organisationId = $organisation->id;
                }
                $new->organisation_id = $organisationId;
            }
            $new->save();
        }, 3);

        return redirect("/register/lots/{$lot->id}")->with('status', $data['mode'] === 'replace'
            ? 'The new owner is recorded. The earlier ownership ended on the same day.'
            : 'The co-owner is recorded.');
    }

    /** One ownership ends on a date; the other owners stay. */
    public function end(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $owner = LotOwner::current()->whereNull('owned_to')->findOrFail($owner);
        $from = $owner->owned_from->toDateString();
        $today = now()->timezone('Australia/Sydney')->toDateString();

        $data = $request->validate([
            'owned_to' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}", "before_or_equal:{$today}"],
        ], [
            'owned_to.required' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.date_format' => 'Give the date the ownership ended as year-month-day.',
            'owned_to.after_or_equal' => 'The ownership cannot end before it began ('.$owner->owned_from->format('j M Y').').',
            'owned_to.before_or_equal' => 'The ownership cannot end after today ('.$today.').',
        ]);

        $owner->owned_to = $data['owned_to'];
        $owner->save();

        return redirect("/register/lots/{$owner->lot_id}")->with('status', 'The ownership is ended.');
    }

    /** Invoices for the lot go to this owner. The tick only moves to a current owner of the lot, so it is never left off. */
    public function receivesInvoice(int $lot, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        $chosen = DB::transaction(function () use ($lot, $owner) {
            $chosen = LotOwner::currentOwnersOf($lot->id)->with(['contact', 'organisation'])->lockForUpdate()->findOrFail($owner);
            LotOwner::moveInvoiceTickTo($chosen);

            return $chosen;
        }, 3);

        $name = $chosen->contact?->name ?? $chosen->organisation->name;

        return redirect("/register/lots/{$lot->id}")->with('status', "Invoices for this lot now go to {$name}.");
    }
}
