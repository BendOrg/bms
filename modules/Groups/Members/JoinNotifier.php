<?php

namespace Modules\Groups\Members;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Mail\JoinAnswered;
use Modules\Groups\Mail\JoinRequested;
use Modules\Groups\Models\Group;
use Modules\Groups\Models\GroupMembership;

/**
 * Who hears about a request to join, and the letters themselves (#369). Called after the change commits, never
 * inside the transaction (rule 17).
 */
class JoinNotifier
{
    public function __construct(private readonly Groups $groups, private readonly Access $access) {}

    /**
     * The convenors of the group and, for a team, of its focus group, who have a log-in, except $except (the
     * person asking). When that leaves nobody, the holders of receive-join-request-emails instead.
     *
     * @return Collection<int, Contact>
     */
    public function recipients(Group $group, Contact $except): Collection
    {
        $ids = $this->groups->convenorIds($group);
        $parent = $group->kind === 'team' && $group->parent_id !== null ? $this->groups->find((int) $group->parent_id) : null;
        if ($parent !== null && $parent->kind === 'focus_group') {
            $ids = array_values(array_unique([...$ids, ...$this->groups->convenorIds($parent)]));
        }

        $users = $this->reachable()->whereIn('id', $ids)->where('id', '!=', $except->id)->get();
        if ($users->isNotEmpty()) {
            return $users;
        }

        return $this->reachable()->whereIn('id', $this->access->holders('receive-join-request-emails')->modelKeys())
            ->where('id', '!=', $except->id)->get();
    }

    /** Tells those who may answer that someone has asked. */
    public function requested(GroupMembership $request): void
    {
        $group = Group::query()->findOrFail($request->group_id);
        $person = Contact::query()->findOrFail($request->contact_id);
        foreach ($this->recipients($group, $person) as $to) {
            Mail::to($to)->queue(new JoinRequested($group, $person));
        }
    }

    /** Tells the person who asked (or whoever looks after them) the answer. */
    public function answered(GroupMembership $request, bool $accepted): void
    {
        $group = Group::query()->findOrFail($request->group_id);
        $person = Contact::query()->findOrFail($request->contact_id);
        foreach ($person->mailTo() as $to) {
            Mail::to($to)->queue(new JoinAnswered($group, $accepted, $request->refusal_note, $to->id !== $person->id ? $person->first_name : null));
        }
    }

    /** @return Builder<Contact> */
    private function reachable(): Builder
    {
        return Contact::query()->where('active', true)->whereNull('withdrawn_at')
            ->where('login', '!=', LoginKind::None->value)->orderBy('id');
    }
}
