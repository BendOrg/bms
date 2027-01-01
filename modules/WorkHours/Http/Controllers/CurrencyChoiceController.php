<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\RegisterReader;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Obligations\OwnCurrency;

/**
 * The currency a lot owner pays their work-hour bill in, recorded on the lot page (#72 follow-up). Dated like a
 * signed policy: a later choice takes over from its date, and a mistake is withdrawn rather than edited.
 */
class CurrencyChoiceController extends Controller
{
    public function __construct(private readonly RegisterReader $register) {}

    public function store(Request $request, int $owner): RedirectResponse
    {
        Gate::authorize('edit-register');
        $owner = $this->register->ownership($owner) ?? abort(404);
        $today = BendDate::todayString();
        // Only the owner who pays the invoices chooses how they pay the work-hour bill.
        if (! $owner->receivesInvoice || ($owner->to !== null && $owner->to->toDateString() < $today)) {
            throw ValidationException::withMessages(['currency' => 'Only the owner who receives the invoices chooses the work hours currency.']);
        }
        $from = $owner->from->toDateString();

        $data = $request->validate([
            'currency' => ['required', Rule::in(CurrencyChoice::CURRENCIES)],
            'effective_from' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}",
                Rule::unique('currency_choices', 'effective_from')->where('lot_owner_id', $owner->id)->whereNull('withdrawn_at')],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'currency.required' => 'Choose the currency.',
            'currency.in' => 'Choose the currency.',
            'effective_from.required' => 'Give the date the choice starts as year-month-day.',
            'effective_from.date_format' => 'Give the date the choice starts as year-month-day.',
            'effective_from.after_or_equal' => 'The choice cannot start before the ownership began ('.$owner->from->format('j M Y').').',
            'effective_from.unique' => 'This owner already has a choice starting that day; withdraw it first.',
        ]);

        // The ownership is locked before the date is checked again, so a double click cannot record the choice twice (#193).
        $choice = DB::transaction(function () use ($owner, $data) {
            $this->register->lockOwnership($owner->id) ?? abort(404);
            $taken = CurrencyChoice::current()->where('lot_owner_id', $owner->id)->whereDate('effective_from', $data['effective_from'])->exists();
            if ($taken) {
                throw ValidationException::withMessages(['effective_from' => 'This owner already has a choice starting that day; withdraw it first.']);
            }

            $choice = new CurrencyChoice;
            $choice->lot_owner_id = $owner->id;
            $choice->currency = $data['currency'];
            $choice->effective_from = $data['effective_from'];
            $notes = trim((string) ($data['notes'] ?? ''));
            $choice->notes = $notes === '' ? null : $notes;
            $choice->save();

            return $choice;
        }, 3);

        $name = CurrencyChoice::label($choice->currency, CurrencyChoice::alternativeName());
        $person = Contact::query()->find($owner->contactId)?->name;

        return redirect()->route('register.lots.show', $owner->lotId)
            ->with('status', "{$person} pays work hours in {$name} from {$choice->effective_from->format('j M Y')}.");
    }

    /** The owner's own choice, with no date to give (#475). */
    public function choose(Request $request, OwnCurrency $own, int $owner): RedirectResponse
    {
        Gate::authorize('manage-own-tenancies');
        $message = 'Choose the currency.';
        $data = $request->validate(['currency' => ['required', Rule::in(CurrencyChoice::CURRENCIES)]], ['currency.required' => $message, 'currency.in' => $message]);
        $person = $request->user();
        abort_unless($person instanceof Contact, 403);
        $ownership = $own->choose($person, $owner, $data['currency']);

        return redirect(route('register.lots.show', $ownership->lotId, false).'#owner-'.$ownership->id)
            ->with('status', 'Saved. You pay work hours in '.CurrencyChoice::label($data['currency'], CurrencyChoice::alternativeName()).'.');
    }

    public function withdraw(Request $request, int $choice): RedirectResponse
    {
        Gate::authorize('edit-register');
        $message = 'Give a reason for withdrawing it.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        $withdrawn = DB::transaction(function () use ($choice, $reason) {
            $fresh = CurrencyChoice::current()->lockForUpdate()->findOrFail($choice);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect()->route('register.lots.show', $withdrawn->lotId())->with('status', 'The currency choice is withdrawn.');
    }
}
