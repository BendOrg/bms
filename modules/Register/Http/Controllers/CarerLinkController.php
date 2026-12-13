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
use Modules\Register\Models\CarerLink;

/**
 * The Secretary and Treasurer add and end carer links, and withdraw one entered by mistake.
 * The controls sit on the contact's page.
 */
class CarerLinkController extends Controller
{
    public function store(Request $request, int $contact): RedirectResponse
    {
        Gate::authorize('edit-register');
        $person = Contact::current()->findOrFail($contact);
        abort_if($person->isRemovalWaiting(), 422, Contact::REMOVAL_WAITING);

        $data = $request->validate([
            'carer_contact_id' => ['required', 'integer', Rule::exists('contacts', 'id')->whereNull('withdrawn_at')->whereNull('removed_at')->whereNotIn('id', Contact::waitingRemovalIds())],
            'from' => ['required', 'date_format:Y-m-d'],
        ], [
            'carer_contact_id.required' => 'Pick the carer or parent.',
            'carer_contact_id.exists' => 'Pick the carer or parent.',
            'from.required' => 'Give the date they began looking after them, as year-month-day.',
            'from.date_format' => 'Give the date they began looking after them, as year-month-day.',
        ]);
        $carer = Contact::current()->findOrFail((int) $data['carer_contact_id']);

        if ($carer->id === $person->id) {
            throw ValidationException::withMessages(['carer_contact_id' => 'A contact cannot be their own carer.']);
        }
        if ($carer->isOrganisation() || $person->isOrganisation()) {
            throw ValidationException::withMessages(['carer_contact_id' => 'An organisation cannot be a carer or be looked after.']);
        }

        DB::transaction(function () use ($person, $carer, $data) {
            // A new link runs on from its start, so any link for the pair not ended by then would overlap it.
            $open = CarerLink::query()->whereNull('withdrawn_at')
                ->where('contact_id', $person->id)->where('carer_contact_id', $carer->id)
                ->where(fn ($q) => $q->whereNull('to')->orWhere('to', '>', $data['from']))
                ->lockForUpdate()->exists();
            if ($open) {
                throw ValidationException::withMessages(['carer_contact_id' => "{$carer->name} already looks after {$person->name}."]);
            }

            $link = new CarerLink;
            $link->contact_id = $person->id;
            $link->carer_contact_id = $carer->id;
            $link->from = $data['from'];
            $link->save();
        }, 3);

        return redirect("/contacts/{$person->id}")->with('status', "{$carer->name} now looks after {$person->name}.");
    }

    public function end(Request $request, int $link): RedirectResponse
    {
        Gate::authorize('edit-register');
        $link = CarerLink::query()->whereNull('withdrawn_at')->whereNull('to')->findOrFail($link);
        $from = $link->from->toDateString();

        $data = $request->validate([
            'to' => ['required', 'date_format:Y-m-d', "after_or_equal:{$from}"],
        ], [
            'to.required' => 'Give the first day they no longer look after them, as year-month-day.',
            'to.date_format' => 'Give the first day they no longer look after them, as year-month-day.',
            'to.after_or_equal' => 'The link cannot end before it began ('.$link->from->format('j M Y').').',
        ]);

        $link->to = $data['to'];
        $link->save();

        return redirect("/contacts/{$link->contact_id}")->with('status', 'The carer link is ended.');
    }

    public function withdraw(Request $request, int $link): RedirectResponse
    {
        Gate::authorize('edit-register');
        $message = 'Give a reason for withdrawing it.';
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']], ['reason.required' => $message]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => $message]);
        }

        $withdrawn = DB::transaction(function () use ($link, $reason) {
            $fresh = CarerLink::query()->whereNull('withdrawn_at')->lockForUpdate()->findOrFail($link);
            $fresh->withdraw($reason);

            return $fresh;
        }, 3);

        return redirect("/contacts/{$withdrawn->contact_id}")->with('status', 'The carer link is withdrawn.');
    }
}
