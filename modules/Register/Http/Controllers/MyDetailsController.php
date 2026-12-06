<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Models\Contact;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\ChangeRequest;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\RoleHelp;
use Modules\Register\Register\WhoLivesWhere;

/**
 * What a resident sees of themselves: the welcome on first log-in, My details, and the
 * corrections they send to the Secretary. A resident edits their own contact details and
 * groups. Where and how they live is never edited here; they ask the Secretary.
 */
class MyDetailsController extends Controller
{
    public function show(Request $request)
    {
        $person = $this->target($request);
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;
        $welcome = $isSelf && $person->details_confirmed_at === null && $person->carer_contact_id === null && ! $request->has('person');
        $today = now()->timezone('Australia/Sydney');

        $homes = Occupancy::current()->where('contact_id', $person->id)
            ->where('moved_in', '<=', $today->toDateString())
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today->toDateString()))
            ->with('household.lot')->orderBy('moved_in')->orderBy('id')->get()
            ->map(function (Occupancy $o) use ($today) {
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
            'emailEditable' => $isSelf || $person->access_level === AccessLevel::None,
            'email' => $person->email,
            'stays' => $isSelf ? $homes->filter(fn ($h) => in_array($h['occupancy']->role, StayController::ROLES, true) && $h['occupancy']->expected_until !== null)->pluck('occupancy') : collect(),
            'stayHouseholds' => $isSelf ? $this->stayHouseholds($person, $today) : collect(),
            'homes' => $homes,
            'homeText' => $this->homeText($person),
            // A former resident sees no group.
            'showGroups' => ! $viewer->isFormerResident(),
            'groups' => Group::current()->with('parent')->get()->sortBy(fn (Group $g) => $g->label())->values(),
            'memberOf' => $person->memberships()->pluck('group_id')->all(),
            'looksAfter' => $isSelf ? Contact::current()->where('carer_contact_id', $person->id)->orderBy('first_name')->get() : collect(),
            'carer' => $isSelf ? null : $viewer,
        ]);
    }

    public function update(Request $request, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        $person = $this->target($request);
        $this->save($request, $person, $changeEmail);

        $query = $person->id === $request->user()->id ? '' : "?person={$person->id}";

        return redirect('/me'.$query)->with('status', 'Saved.');
    }

    /** Saving the welcome: the details are checked, so the screen does not come back. */
    public function confirm(Request $request, ChangeLoginEmail $changeEmail): RedirectResponse
    {
        $person = $this->own($request);
        $homeFix = $this->homeFix($request, required: false);

        DB::transaction(function () use ($request, $person, $changeEmail, $homeFix) {
            $this->save($request, $person, $changeEmail);
            if ($homeFix !== null) {
                $this->raiseCorrection($person, $homeFix);
            }
            $person->details_confirmed_at = now();
            $person->save();
        });

        return redirect('/')->with('status', "Thank you, that's all done.".($homeFix !== null ? ' The Secretary will check the change to where you live.' : ''));
    }

    public function correction(Request $request): RedirectResponse
    {
        $person = $this->target($request);
        $text = $this->homeFix($request, required: true);

        $this->raiseCorrection($person, $text);

        $query = $person->id === $request->user()->id ? '' : "?person={$person->id}";

        return redirect('/me'.$query)->with('status', 'Thank you. The Secretary will check where you live.');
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
        // A former resident sees only their own details.
        abort_if($own->isFormerResident() && $person->id !== $own->id, 403);
        $allowed = $person->id === $own->id || $person->carer_contact_id === $own->id;
        abort_unless($allowed, 403);

        return $person;
    }

    private function own(Request $request): Contact
    {
        $own = $request->user();
        abort_if($own->withdrawn_at !== null, 404);

        return $own;
    }

    private function homeFix(Request $request, bool $required): ?string
    {
        $text = trim((string) $request->input('where_i_live', ''));
        if ($text === '') {
            if ($required) {
                throw ValidationException::withMessages(['where_i_live' => 'Tell the Secretary what it should be.']);
            }

            return null;
        }
        if (mb_strlen($text) > 255) {
            throw ValidationException::withMessages(['where_i_live' => 'Please keep it to 255 characters.']);
        }

        return $text;
    }

    private function raiseCorrection(Contact $person, string $text): void
    {
        $change = new ChangeRequest;
        $change->contact_id = $person->id;
        $change->field = 'where_i_live';
        $change->current_value = Str::limit($this->homeText($person), 255, '');
        $change->requested_value = $text;
        $change->save();
    }

    private function homeText(Contact $person): string
    {
        $households = (new WhoLivesWhere)->householdsOf($person, now()->timezone('Australia/Sydney'))->load('lot');

        return $households->isEmpty()
            ? 'Not living at Bend'
            : $households->map(fn ($h) => "Lot {$h->lot->lot_no}, {$h->label}")->implode(' and ');
    }

    /** Saves name, contact details, birth date and groups. A field the form did not send is left alone. */
    private function save(Request $request, Contact $person, ChangeLoginEmail $changeEmail): void
    {
        $viewer = $request->user();
        $isSelf = $person->id === $viewer->id;

        $input = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'groups' => ['nullable', 'array'],
            'groups.*' => ['integer', Rule::exists('groups', 'id')->whereNull('withdrawn_at')],
        ], [
            'first_name.required' => 'Your first name is needed.',
            'last_name.required' => 'Your last name is needed.',
            'email.email' => "That email address doesn't look right. Please check it.",
            'birth_date.date_format' => 'Give the birth date as year-month-day.',
            'birth_date.before_or_equal' => 'A birth date cannot be in the future.',
        ]);

        $data = ['first_name' => trim($input['first_name']), 'last_name' => trim($input['last_name'])];
        if ($data['first_name'] === '' || $data['last_name'] === '') {
            throw ValidationException::withMessages(['first_name' => 'First and last name are needed.']);
        }
        foreach (['phone', 'mobile', 'address', 'birth_date'] as $key) {
            if ($request->exists($key)) {
                $value = trim((string) ($input[$key] ?? ''));
                $data[$key] = $value === '' ? null : $value;
            }
        }

        // Someone's own log-in follows the email they give here. Someone else's log-in is theirs to change.
        $newLoginEmail = null;
        if ($request->exists('email') && ($isSelf || $person->access_level === AccessLevel::None)) {
            $email = Str::lower(trim((string) ($input['email'] ?? '')));
            if ($email === '' && $isSelf) {
                throw ValidationException::withMessages(['email' => 'Your log-in is by email, so the email cannot be blank.']);
            }
            if ($isSelf) {
                $newLoginEmail = Str::lower((string) $person->email) !== $email ? $email : null;
            } else {
                $data['email'] = $email === '' ? null : $email;
            }
        }

        // A former resident sees and changes no group, whatever the form sends.
        $groupIds = $request->boolean('groups_sent') && ! $viewer->isFormerResident()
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
}
