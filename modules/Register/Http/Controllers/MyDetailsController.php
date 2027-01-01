<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\Removals;
use Modules\Core\Support\BendDate;
use Modules\Groups\Api\Groups;
use Modules\Groups\Members\GroupMemberships;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Contacts\OwnDetails;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\OwnStays;
use Modules\Register\Occupancy\WhoLivesWhere;
use Modules\Register\Pages\LotPage;

/**
 * What a resident sees of themselves: the welcome on first log-in and My details. People
 * change their own name, email, phone, mobile, address and groups here, and
 * a carer the same details for the person they look after. Where they live stays with the
 * Secretary; they ask in person or by email.
 */
class MyDetailsController extends Controller
{
    public function show(Request $request, Groups $groups, LotPage $lotPage, WhoLivesWhere $where): View
    {
        $person = $this->target($request);
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;
        // Without edit-my-details (the auditor, a log-in in no group) the details are shown without a form,
        // and nobody is welcomed. A leaving user keeps the form, as their own page.
        $readOnly = OwnDetails::readOnly($viewer);
        $welcome = ! $readOnly && $isSelf && $person->details_confirmed_at === null && $person->carers()->isEmpty() && ! $request->has('person');
        $today = BendDate::now();

        $homes = Occupancy::current()->where('contact_id', $person->id)
            ->livingOn($today->toDateString())
            ->with('household.lot')->orderBy('moved_in')->orderBy('id')->get()
            ->map(fn (Occupancy $o) => ['occupancy' => $o, 'record' => RegisterReader::stayOf($o)]);

        $stays = $isSelf ? $homes->filter(fn ($h) => in_array($h['occupancy']->role, OwnStays::ROLES, true) && $h['occupancy']->expected_until !== null)->pluck('occupancy') : collect();
        $lots = $isSelf && ! $welcome ? $this->lots($person, $homes->pluck('occupancy'), $stays, $lotPage, $where) : [];
        $lotsShown = array_map(fn (array $own): int => $own['lot']->id, $lots);

        return view($welcome ? 'register::me.welcome' : 'register::me.show', [
            'person' => $person,
            'isSelf' => $isSelf,
            'readOnly' => $readOnly,
            // A leaving user records no stays, and nobody without edit-my-details changes anything.
            'recordsStays' => $isSelf && ! $readOnly && ! $viewer->isLeavingUser(),
            'emailEditable' => $this->emailEditable($person),
            'email' => $person->email,
            'stays' => $stays,
            'stayRoles' => Occupancy::roleChoices(OwnStays::ROLES),
            'stayHouseholds' => $isSelf ? $this->stayHouseholds($person, $today) : collect(),
            'homes' => $homes,
            'lots' => $lots,
            // The homes no lot section shows: a stay one recorded oneself, say, which does not open that lot (#180).
            'homesApart' => $homes->reject(fn ($h) => in_array($h['occupancy']->household->lot_id, $lotsShown, true))->values(),
            'seesRegister' => Gate::forUser($viewer)->allows('view-register'),
            'homeText' => $this->homeText($person),
            // A leaving user sees no group.
            'showGroups' => ! $viewer->isLeavingUser(),
            'groups' => $groups->current(),
            'memberOf' => GroupMemberships::groupIds($person),
            'memberships' => GroupMemberships::byGroup($person),
            'roleGroups' => GroupMemberships::roleGroupIds($person),
            // A leaving user cannot open the people they looked after, so they are not listed.
            'looksAfter' => $isSelf && ! $viewer->isLeavingUser() ? $person->caredFor() : collect(),
            'carer' => $isSelf ? null : $viewer,
            'removalRequest' => $removalRequest = RemovalRequest::query()->where('contact_id', $person->id)->whereIn('status', RemovalRequest::OPEN)->first(),
            'mayWithdrawRemoval' => $removalRequest !== null && Removals::mayWithdraw($removalRequest, $viewer),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_if(OwnDetails::readOnly($request->user()), 403, 'You can read your details but not change them.');
        $person = $this->target($request);
        $this->save($request, $person);

        $query = $person->id === $request->user()->id ? '' : "?person={$person->id}";

        return redirect(route('register.me').$query)->with('status', 'Saved.');
    }

    /**
     * The lots the person lives on, sits for or owns, each with all its page shows, those lived on first (#474). One may
     * own several, or live on one and own another. Whoever sees the register has the lot pages for it.
     *
     * @param  Collection<int, Occupancy>  $homes
     * @param  Collection<int, Occupancy>  $endable  the stays the person may end themselves
     * @return list<array<string, mixed>>
     */
    private function lots(Contact $person, Collection $homes, Collection $endable, LotPage $page, WhoLivesWhere $where): array
    {
        if ($person->isLeavingUser() || Gate::forUser($person)->allows('view-register')) {
            return [];
        }

        $lotsOf = fn (Collection $stays): array => $stays->pluck('household.lot_id')->all();
        $livedOn = $lotsOf($homes->reject(fn (Occupancy $o) => $o->isStay()));
        $stayedAt = $lotsOf($homes->filter(fn (Occupancy $o) => $o->isStay()));
        $owned = LotOwner::current()->where('contact_id', $person->id)->owningOn(BendDate::todayString())->pluck('lot_id')->all();

        return Lot::current()->whereIn('id', $where->visibleLotIds($person))->get()
            ->sortBy([
                fn (Lot $a, Lot $b) => in_array($b->id, $livedOn, true) <=> in_array($a->id, $livedOn, true),
                fn (Lot $a, Lot $b) => strnatcmp((string) $a->lot_no, (string) $b->lot_no),
            ])
            ->map(fn (Lot $lot) => [...$page->data($lot, $person), 'livesOn' => in_array($lot->id, $livedOn, true), 'staysAt' => in_array($lot->id, $stayedAt, true), 'owns' => in_array($lot->id, $owned, true),
                'endableStays' => $endable->where('household.lot_id', $lot->id)])
            ->values()->all();
    }

    /** Saving the welcome: the details are checked, so the screen does not come back. */
    public function confirm(Request $request): RedirectResponse
    {
        abort_if(OwnDetails::readOnly($request->user()), 403, 'You can read your details but not change them.');
        $person = $this->own($request);

        DB::transaction(function () use ($request, $person) {
            $this->save($request, $person);
            $person->details_confirmed_at = now();
            $person->save();
        });

        return redirect()->route('home')->with('status', "Thank you, that's all done.");
    }

    /** Current households the person could stay at: not one they already live in or are staying at. */
    private function stayHouseholds(Contact $person, CarbonInterface $today): Collection
    {
        $own = Occupancy::current()->where('contact_id', $person->id)
            ->notEndedBy($today->toDateString())
            ->pluck('household_id');

        return Household::current()->whereNotIn('id', $own)->with('lot')->get()
            ->filter(fn (Household $h) => $h->lot !== null && $h->lot->withdrawn_at === null)
            ->sortBy(fn (Household $h) => $h->lot->lot_no.' '.$h->label, SORT_NATURAL)->values();
    }

    /** The contact whose details are shown: their own, or one they look after (`?person=`). */
    private function target(Request $request): Contact
    {
        $own = $this->own($request);
        $asked = $request->query('person', $request->input('person'));

        if ($asked === null || $asked === '') {
            return $own;
        }

        $person = Contact::current()->find((int) $asked);
        abort_if($person === null, 404);
        // A leaving user sees only their own details.
        abort_if($own->isLeavingUser() && $person->id !== $own->id, 403);
        $allowed = $person->id === $own->id || $own->isCarerOf($person);
        abort_unless($allowed, 403);

        return $person;
    }

    private function own(Request $request): Contact
    {
        $own = $request->user();
        abort_if($own->withdrawn_at !== null, 404);

        return $own;
    }

    private function homeText(Contact $person): string
    {
        $households = (new WhoLivesWhere)->householdsOf($person, BendDate::now())->load('lot');

        return $households->isEmpty()
            ? 'Not living at Bend'
            : $households->map(fn ($h) => "Lot {$h->lot->lot_no}, {$h->label}")->implode(' and ');
    }

    /**
     * Saves what people change for themselves, or a carer for the person they look after: name,
     * email (of someone without a log-in), phone, mobile, address and address for service. Log-in, notes and
     * organisation name stay with the Secretary and are ignored here, whatever the form sends. A
     * field the form did not send is left alone.
     */
    private function save(Request $request, Contact $person): void
    {
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;

        $input = $request->validate([
            'first_name' => [Rule::requiredIf($request->exists('first_name')), 'string', 'max:100'],
            'last_name' => [Rule::requiredIf($request->exists('last_name')), 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'address_for_service' => ['nullable', 'string', 'max:500'],
        ], [
            'email.email' => "That email address doesn't look right. Please check it.",
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
        ]);

        $data = [];
        foreach (['first_name', 'last_name'] as $key) {
            if ($request->exists($key)) {
                $data[$key] = trim((string) $input[$key]);
            }
        }
        foreach (['phone', 'mobile', 'address', 'address_for_service'] as $key) {
            if ($request->exists($key)) {
                $value = trim((string) ($input[$key] ?? ''));
                $data[$key] = $value === '' ? null : $value;
            }
        }

        // A log-in's email is not changed here: the person moves it on /me/email, with their password and a link
        // to the new address (#155). A carer sets the email only of someone without a log-in: moving someone's
        // log-in to an address the carer controls would let them reset the password.
        $setEmail = $request->exists('email') && $this->emailEditable($person);
        $email = null;
        if ($setEmail) {
            $email = Str::lower(trim((string) ($input['email'] ?? '')));
            // Set on its own, not mass-assigned: email is not fillable, so a log-in's email moves only through ChangeLoginEmail.
            $email = $email === '' ? null : $email;
        } elseif ($isSelf && $person->hasLogin() && $request->exists('email')
            && Str::lower(trim((string) ($input['email'] ?? ''))) !== Str::lower((string) $person->email)) {
            throw ValidationException::withMessages(['email' => 'Your email is your log-in. Change it with "Change your log-in email", which asks for your password.']);
        }

        DB::transaction(function () use ($person, $data, $setEmail, $email) {
            if ($setEmail) {
                $person->lockWhileWithoutLogin();
            }
            $person->fill($data);
            if ($setEmail) {
                $person->email = $email;
            }
            $person->save();
        });
    }

    /** The email is a field here only for someone without a log-in; a log-in's email moves on /me/email. */
    private function emailEditable(Contact $person): bool
    {
        return ! $person->hasLogin();
    }
}
