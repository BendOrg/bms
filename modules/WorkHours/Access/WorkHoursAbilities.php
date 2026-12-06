<?php

namespace Modules\WorkHours\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;

class WorkHoursAbilities
{
    public static function register(): void
    {
        Gate::define('record-for-others', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary));

        // A group's current convenors (the membership role, not the access level), and the Treasurer and Secretary for any group.
        // Under a withdrawn group only the Treasurer and Secretary are left, to settle its existing tasks and jobs;
        // new tasks, projects and jobs under it are refused where they are added, not here.
        Gate::define('manage-group-tasks', function (Contact $user, Group $group) {
            if (self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary)) {
                return true;
            }
            if ($group->withdrawn_at !== null || $user->access_level === AccessLevel::Auditor) {
                return false;
            }

            return self::convenes($user, $group);
        });

        Gate::define('view-wh-periods', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Auditor));

        // Marking possible doubles as looked at and kept; the Auditor reads only.
        Gate::define('keep-doubles', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper));

        Gate::define('view-wh-reports', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('manage-exemptions', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        Gate::define('view-exemptions', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary, AccessLevel::Auditor));

        Gate::define('manage-paper-sheets', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper, AccessLevel::Secretary));

        Gate::define('withdraw-any-entry', fn (Contact $user) => self::is($user, AccessLevel::Treasurer, AccessLevel::Secretary));

        // The Treasurer and Secretary may withdraw any entry; anyone else only their own online
        // entries (they did the work or entered it) while the work date can still be recorded.
        Gate::define('withdraw-entry', function (Contact $user, Entry $entry) {
            if ($entry->withdrawn_at !== null) {
                return false;
            }
            if (Gate::forUser($user)->allows('withdraw-any-entry')) {
                return true;
            }
            if ($user->access_level === AccessLevel::Auditor || $entry->paper_sheet_id !== null) {
                return false;
            }
            // A board claim is taken back only through the board ("not finished"), never withdrawn by its claimer.
            // A claim is always an entry on its job's board task, so the task says it.
            if ($entry->task?->is_board) {
                return false;
            }
            $person = $user->person;
            $own = (int) $entry->entered_by === $user->id
                || ($person !== null && $person->withdrawn_at === null && (int) $entry->worker_person_id === $person->id);

            return $own && app(RecordingWindow::class)->allows(CarbonImmutable::parse($entry->work_date), CarbonImmutable::now());
        });
        // Checking a claimed board job (done or not finished): the group's managers, never the person
        // who did the job. When a convenor of the group did it, the Bookkeeper may check it too.
        Gate::define('check-board-job', function (Contact $user, BoardJob $job) {
            if ($user->access_level === AccessLevel::Auditor || self::didJob($user, $job)) {
                return false;
            }
            $job->loadMissing('task.project.group');
            $group = $job->task->project->group;
            if (Gate::forUser($user)->allows('manage-group-tasks', $group)) {
                return true;
            }

            return $user->access_level === AccessLevel::Bookkeeper
                && $group->withdrawn_at === null
                && $job->taken_by_person_id !== null
                && GroupMembership::query()
                    ->where('person_id', $job->taken_by_person_id)
                    ->where('group_id', $group->id)
                    ->where('group_role', 'convenor')
                    ->whereNull('withdrawn_at')
                    ->exists();
        });

        // Withdrawing a board job: its poster, or the group's managers. Never the Auditor.
        Gate::define('withdraw-board-job', function (Contact $user, BoardJob $job) {
            if ($user->access_level === AccessLevel::Auditor) {
                return false;
            }
            if ((int) $job->posted_by === $user->id) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('manage-group-tasks', $job->task->project->group);
        });

        // A board job's claim photo: the group's managers, the Treasurer, the Bookkeeper and the claimer.
        Gate::define('view-board-photo', function (Contact $user, BoardJob $job) {
            if (self::is($user, AccessLevel::Treasurer, AccessLevel::Bookkeeper) || self::didJob($user, $job)) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('manage-group-tasks', $job->task->project->group);
        });
    }

    private static function convenes(Contact $user, Group $group): bool
    {
        $person = $user->person;
        if ($person === null || $person->withdrawn_at !== null) {
            return false;
        }

        return GroupMembership::query()
            ->where('person_id', $person->id)
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at')
            ->exists();
    }

    /** Whether the user is the person who took (and so did) the board job. */
    private static function didJob(Contact $user, BoardJob $job): bool
    {
        $person = $user->person;

        return $person !== null && $job->taken_by_person_id !== null && (int) $job->taken_by_person_id === $person->id;
    }

    private static function is(Contact $user, AccessLevel ...$levels): bool
    {
        return in_array($user->access_level, $levels, true);
    }
}
