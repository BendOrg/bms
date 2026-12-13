<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * Adds people to an access group and takes them out, for whoever holds manage-group-members, in any group.
 * Nobody adds or removes themselves, a system admin included. Every change is audited through the model.
 */
class AccessGroupMemberController extends Controller
{
    public function add(Request $request, string $group): RedirectResponse
    {
        [$group, $person] = $this->checked($request, $group);
        if ($person->isRemovalWaiting()) {
            throw ValidationException::withMessages(['contact_id' => Contact::REMOVAL_WAITING]);
        }
        // Only a log-in can use what a group gives; a leaving user is in no group.
        if (! in_array($person->login, [LoginKind::User, LoginKind::SystemAdmin], true)) {
            throw ValidationException::withMessages(['contact_id' => "{$person->name} has no log-in, so they cannot join an access group."]);
        }

        try {
            DB::transaction(fn () => $group->addMember($person, $request->user()));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['contact_id' => $e->getMessage()]);
        }

        return redirect("/access-groups/{$group->key}#members")->with('status', "{$person->name} is now in {$group->name}.");
    }

    public function remove(Request $request, string $group): RedirectResponse
    {
        [$group, $person] = $this->checked($request, $group);
        $reason = trim((string) $request->input('reason'));
        if ($reason === '' || mb_strlen($reason) > 200) {
            throw ValidationException::withMessages(['reason' => $reason === '' ? 'Give a reason for taking them out of the group.' : 'Keep the reason to 200 characters.']);
        }

        try {
            DB::transaction(fn () => $group->removeMember($person, $request->user(), $reason));
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['contact_id' => $e->getMessage()]);
        }

        return redirect("/access-groups/{$group->key}#members")->with('status', "{$person->name} is no longer in {$group->name}.");
    }

    /** @return array{0: AccessGroup, 1: Contact} the current group and the current person, after the checks every change needs */
    private function checked(Request $request, string $key): array
    {
        Gate::authorize('manage-group-members');
        $group = AccessGroup::query()->where('key', $key)->firstOrFail();
        abort_if($group->withdrawn_at !== null, 422, "{$group->name} is withdrawn, so its members cannot change.");

        $id = $request->input('contact_id');
        if (! is_numeric($id)) {
            throw ValidationException::withMessages(['contact_id' => 'Pick a person.']);
        }
        abort_if((int) $id === $request->user()->id, 403, 'You cannot change your own access groups.');
        $person = Contact::current()->find((int) $id)
            ?? throw ValidationException::withMessages(['contact_id' => 'Pick a person.']);

        return [$group, $person];
    }
}
