<?php

namespace Modules\Groups\Pages;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\PageSlots;
use Modules\Groups\Api\Groups;
use Modules\Groups\GroupsServiceProvider;
use Modules\Groups\Members\MembershipState;
use Modules\Groups\Models\GroupMembership;

/** What Groups adds to the home page (#396): the viewer's own waiting requests, and the requests they may answer. */
final class HomeLines
{
    public function __construct(private readonly Groups $groups) {}

    public function register(PageSlots $slots): void
    {
        $slots->add('home.you.todo', GroupsServiceProvider::KEY, 'groups::home.my-request', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $requests = $this->waiting()->where('contact_id', $viewer->id)->with('group.parent')->orderBy('id')->get();

            return $requests->isEmpty() ? null : ['groups' => $requests->map(fn (GroupMembership $request) => $request->group)->all()];
        });

        $slots->add('home.roles', GroupsServiceProvider::KEY, 'groups::home.join-requests', function (array $context) {
            $viewer = $context['viewer'];
            if (! $viewer instanceof Contact) {
                return null;
            }
            $counts = $this->waiting()->selectRaw('group_id, count(*) as waiting')->groupBy('group_id')->pluck('waiting', 'group_id');
            if ($counts->isEmpty()) {
                return null;
            }
            $lines = [];
            foreach ($this->groups->currentInTreeOrder() as $group) {
                if (isset($counts[$group->id]) && Gate::forUser($viewer)->allows('manage-members-of', $group)) {
                    $lines[] = ['group' => $group, 'count' => (int) $counts[$group->id]];
                }
            }

            return $lines === [] ? null : ['lines' => $lines];
        });
    }

    /** @return Builder<GroupMembership> */
    private function waiting(): Builder
    {
        return GroupMembership::query()->whereNull('withdrawn_at')->where('state', MembershipState::Requested->value);
    }
}
