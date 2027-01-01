<?php

namespace Modules\WorkHours\Groups;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Pages\PageSlots;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Tasks\OwnTasks;
use Modules\WorkHours\Tasks\ProjectLists;
use Modules\WorkHours\WorkHoursServiceProvider;

/** Work hours' part of a group's page: its open projects with their tasks (#417) and jobs (#445). */
final class GroupPages
{
    public static function register(PageSlots $slots): void
    {
        // The group page. Context: group (Groups' Group). The committee holds no projects, so it gets no section.
        $slots->add('groups.group', WorkHoursServiceProvider::KEY, 'workhours::groups.projects', function (array $c): ?array {
            /** @var Group $group */
            $group = $c['group'];
            if ($group->isCommittee()) {
                return null;
            }
            $user = Auth::user();

            return [
                'group' => $group,
                'projects' => ProjectLists::open(collect([$group]), withJobs: true)->get($group->id, collect()),
                'managesGroup' => Gate::allows('manage-group-tasks', $group),
                'closesGroup' => Gate::allows('close-wh-tasks', $group),
                'ownTaskIds' => $user !== null ? OwnTasks::open($user)->modelKeys() : [],
                'canRecord' => Gate::any(['record-own-hours', 'record-for-others']),
                'canDecline' => Gate::allows('review-tasks'),
                'canAdd' => $user !== null && $user->withdrawn_at === null && Gate::allows('add-task'),
            ];
        });
    }

    /**
     * Where a project form sends the person back to: the group page when the form came from there (`back=group`),
     * Record time (`back=record`, #460), else Task lists. `back` names a page, never an address, so it cannot send anyone off the site.
     */
    public static function wayBack(Request $request, int $groupId, string $groupAnchor, string $listAnchor): string
    {
        return match ($request->input('back')) {
            'group' => route('groups.show', $groupId, false).'#'.$groupAnchor,
            'record' => route('wh.record', [], false),
            default => route('wh.tasks.index', [], false).'#'.$listAnchor,
        };
    }

    /** Back to "Closed tasks and projects" after reopening something there, with the group and words it was filtered by (#452). */
    public static function closedWork(Request $request): string
    {
        return route('wh.tasks.closed', array_filter([
            'group' => $request->integer('group'),
            'q' => $request->string('q')->toString(),
        ]), false);
    }
}
