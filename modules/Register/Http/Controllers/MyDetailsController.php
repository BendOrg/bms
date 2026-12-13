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
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\RoleHelp;
use Modules\Register\Register\WhoLivesWhere;

/**
 * What a resident sees of themselves: the welcome on first log-in and My details. People
 * change their own name, date of birth, email, phone, mobile, address and groups here, and
 * a carer the same details for the person they look after. Where they live stays with the
 * Secretary; they ask in person or by email.
 */
class MyDetailsController extends Controller
{
    public function show(Request $request)
    {
        $person = $this->target($request);
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;
        // Without edit-my-details (the auditor, a log-in in no group) the details are shown without a form,
        // and nobody is welcomed. A leaving user keeps the form, as their own page.
        $readOnly = self::readOnly($viewer);
        $welcome = ! $readOnly && $isSelf && $person->details_confirmed_at === null && $person->carers()->isEmpty() && ! $request->has('person');
        $today = now()->timezone('Australia/Sydney');

        $workHoursOn = app(ModuleRegistry::class)->isOn('workhours');
        $homes = Occupancy::current()->where('contact_id', $person->id)
            ->where('moved_in', '<=', $today->toDateString())
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today->toDateString()))
            ->with('household.lot')->orderBy('moved_in')->orderBy('id')->get()
            ->map(function (Occupancy $o) use ($today, $workHoursOn) {
                if (! $workHoursOn) {
                    return ['occupancy' => $o, 'help' => null];
                }

                try {
                    $help = RoleHelp::for($o->role, $today);
                } catch (MissingPolicySetting) {
                    $help = null;
                }

                return ['occupancy' => $o, 'help' => $help];
            });

        return view($welcome ? 'register::me.welcome' : 'register::me.show', [
            'person' => $person,
            'isSelf' => $isSelf,
            'readOnly' => $readOnly,
            'emailEditable' => $this->emailEditable($person, $isSelf),
            'email' => $person->email,
            'stays' => $isSelf ? $homes->filter(fn ($h) => in_array($h['occupancy']->role, StayController::ROLES, true) && $h['occupancy']->expected_until !== null)->pluck('occupancy') : collect(),
            'stayHouseholds' => $isSelf ? $this->stayHouseholds($person, $today) : collect(),
            'homes' => $homes,
            'homeText' => $this->homeText($person),
            // A leaving user sees no group.
            'showGroups' => ! $viewer->isLeavingUser(),
            'groups' => Group::current()->with('parent')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'memberOf' => $person->memberships()->pluck('group_id')->all(),
            // A leaving user cannot open the people they looked after, so they are not listed.
            'looksAfter' => $isSelf && ! $viewer->isLeavingUser() ? $person->caredFor() : collect(),
            'carer' => $isSelf ? null : $viewer,
            'removalRequest' => $removalRequest = RemovalRequest::query()->where('contact_id', $person->id)->whereIn('status', RemovalRequest::OPEN)->first(),
            'mayWithdrawRemoval' => $removalRequest !== null && Removals::mayWithdraw($removalRequest, $viewer),
        ]);
    }

    public function update(Request $request, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        abort_if(self::readOnly($request->user()), 403, 'You can read your details but not change them.');
        $person = $this->target($request);
        $this->save($request, $person, $changeEmail);

        $query = $person->id === $request->user()->id ? '' : "?person={$person->id}";

        return redirect('/me'.$query)->with('status', 'Saved.');
    }

    /** Saving the welcome: the details are checked, so the screen does not come back. */
    public function confirm(Request $request, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        abort_if(self::readOnly($request->user()), 403, 'You can read your details but not change them.');
        $person = $this->own($request);

        DB::transaction(function () use ($request, $person, $changeEmail) {
            $this->save($request, $person, $changeEmail);
            $person->details_confirmed_at = now();
            $person->save();
        });

        return redirect('/')->with('status', "Thank you, that's all done.");
    }

    /** Current households the person could stay at: not one they already live in or are staying at. */
    private function stayHouseholds(Contact $person, CarbonInterface $today): Collection
    {
        $own = Occupancy::current()->where('contact_id', $person->id)
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today->toDateString()))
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
        $households = (new WhoLivesWhere)->householdsOf($person, now()->timezone('Australia/Sydney'))->load('lot');

        return $households->isEmpty()
            ? 'Not living at Bend'
            : $households->map(fn ($h) => "Lot {$h->lot->lot_no}, {$h->label}")->implode(' and ');
    }

    /**
     * Saves what people change for themselves, or a carer for the person they look after: name,
     * date of birth, email, phone, mobile and address, plus group ticks. Log-in, notes and
     * organisation name stay with the Secretary and are ignored here, whatever the form sends. A
     * field the form did not send is left alone.
     */
    private function save(Request $request, Contact $person, ChangeLoginEmail $changeEmail): void
    {
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;

        $input = $request->validate([
            'first_name' => [Rule::requiredIf($request->exists('first_name')), 'string', 'max:100'],
            'last_name' => [Rule::requiredIf($request->exists('last_name')), 'string', 'max:100'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ], [
            'email.email' => "That email address doesn't look right. Please check it.",
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
            'birth_date.date_format' => 'Give the date of birth as year-month-day.',
            'birth_date.before_or_equal' => 'A date of birth cannot be in the future.',
        ]);

        $data = [];
        foreach (['first_name', 'last_name'] as $key) {
            if ($request->exists($key)) {
                $data[$key] = trim((string) $input[$key]);
            }
        }
        if ($request->exists('birth_date')) {
            $data['birth_date'] = ($input['birth_date'] ?? null) ?: null;
        }
        foreach (['phone', 'mobile', 'address'] as $key) {
            if ($request->exists($key)) {
                $value = trim((string) ($input[$key] ?? ''));
                $data[$key] = $value === '' ? null : $value;
            }
        }

        // A log-in follows the email given here, and its old address is told. A carer sets the email
        // only of someone without a log-in: moving someone's log-in to an address the carer controls
        // would let them reset the password.
        $newLoginEmail = null;
        if ($request->exists('email') && $this->emailEditable($person, $isSelf)) {
            $email = Str::lower(trim((string) ($input['email'] ?? '')));
            if ($person->hasLogin()) {
                if ($email === '') {
                    throw ValidationException::withMessages(['email' => 'Your log-in is by email, so the email cannot be blank.']);
                }
                $newLoginEmail = Str::lower((string) $person->email) !== $email ? $email : null;
            } else {
                $data['email'] = $email === '' ? null : $email;
            }
        }

        // A leaving user sees and changes no group, whatever the form sends.
        $groupIds = $request->boolean('groups_sent') && ! $viewer->isLeavingUser()
            ? array_map('intval', array_unique($input['groups'] ?? [])) : null;

        DB::transaction(function () use ($person, $data, $groupIds, $newLoginEmail, $changeEmail, $viewer) {
            $person->fill($data);
            $person->save();
            if ($newLoginEmail !== null) {
                $changeEmail($person, $newLoginEmail, $viewer);
            }
            if ($groupIds !== null) {
                $person->syncGroups($groupIds);
            }
        });
    }

    /**
     * Whether My details are only shown, not changed: the user lacks edit-my-details. A leaving user keeps
     * the form and the welcome, which LeavingUserLimits allows them, as former residents always could.
     */
    public static function readOnly(Contact $viewer): bool
    {
        return ! $viewer->isLeavingUser() && Gate::forUser($viewer)->denies('edit-my-details');
    }

    /** People change their own email; a carer changes it only for someone without a log-in. */
    private function emailEditable(Contact $person, bool $isSelf): bool
    {
        return $isSelf || ! $person->hasLogin();
    }
}
