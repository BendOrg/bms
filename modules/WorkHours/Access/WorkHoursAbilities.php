<?php

namespace Modules\WorkHours\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\WorkHoursServiceProvider;

class WorkHoursAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('record-own-hours', WorkHoursServiceProvider::KEY, 'Record my own hours', 'Record hours one worked, and withdraw one\'s own entries while their date can still be recorded.', true, selfService: true),
            new AbilityDefinition('record-for-others', WorkHoursServiceProvider::KEY, 'Record hours for others', 'Record hours that someone else worked.', true),
            new AbilityDefinition('add-task', WorkHoursServiceProvider::KEY, 'Add tasks', 'Add a task to a group\'s project, for its convenors to approve.', true, selfService: true),
            new AbilityDefinition('use-board', WorkHoursServiceProvider::KEY, 'Use the job board', 'Post, take, give back and claim jobs on the job board.', true, selfService: true),
            new AbilityDefinition('manage-any-group-tasks', WorkHoursServiceProvider::KEY, 'Manage every group\'s tasks', 'Approve, decline and close tasks, and run projects and board jobs, for any group.', true),
            new AbilityDefinition('manage-wh-member-tasks', WorkHoursServiceProvider::KEY, 'Manage tasks of groups one belongs to', 'Approve, decline and close tasks, and run projects and board jobs, for a group one is a current member of.', true, selfService: true),
            new AbilityDefinition('review-tasks', WorkHoursServiceProvider::KEY, 'Decline late tasks', 'Decline a task even after its hours can no longer be recorded.', true),
            new AbilityDefinition('receive-task-review-emails', WorkHoursServiceProvider::KEY, 'Get emails about tasks with no convenor', 'Get the email about a new task when its group has no other convenor to ask.', false),
            new AbilityDefinition('check-wh-lone-member-jobs', WorkHoursServiceProvider::KEY, 'Check a lone member\'s board jobs', 'Check a board job that the only current member of its own group did.', true),
            new AbilityDefinition('view-any-board-photo', WorkHoursServiceProvider::KEY, 'See every board photo', 'See the photo sent with any claimed board job.', false),
            new AbilityDefinition('view-wh-periods', WorkHoursServiceProvider::KEY, 'See hours periods', 'See each period\'s hours, the shortfall list and possible doubles.', false),
            new AbilityDefinition('view-wh-households', WorkHoursServiceProvider::KEY, 'See who did what', 'See the tasks each household and each person did in a period, by name.', false, requires: ['view-wh-periods']),
            new AbilityDefinition('bill-wh-periods', WorkHoursServiceProvider::KEY, 'Mark periods billed', 'Mark an ended period billed once its invoices are entered, which stores the shortfall list and stops its figures changing, and withdraw that mark.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('manage-wh-org-deals', WorkHoursServiceProvider::KEY, 'Manage organisations\' work hours deals', 'Record and withdraw an organisation\'s deal to pool its lots\' work hours, on its contact page.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('keep-doubles', WorkHoursServiceProvider::KEY, 'Keep possible doubles', 'Mark possible double entries as looked at and kept.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('view-wh-reports', WorkHoursServiceProvider::KEY, 'See GM reports', 'See the work-hours reports for the general meeting.', false),
            new AbilityDefinition('view-exemptions', WorkHoursServiceProvider::KEY, 'See exemptions', 'See who is exempt from work hours, and why.', false),
            new AbilityDefinition('manage-exemptions', WorkHoursServiceProvider::KEY, 'Manage exemptions', 'Add and withdraw exemptions from work hours.', true, requires: ['view-exemptions']),
            new AbilityDefinition('manage-paper-sheets', WorkHoursServiceProvider::KEY, 'Enter paper sheets', 'Enter, check and withdraw handed-in paper sheets, and print anyone\'s sheet.', true),
            new AbilityDefinition('withdraw-any-entry', WorkHoursServiceProvider::KEY, 'Withdraw any entry', 'Withdraw anyone\'s hours entry, whenever it was worked.', true),
            new AbilityDefinition('move-wh-entries', WorkHoursServiceProvider::KEY, 'Move entries to another task', 'Move anyone\'s entry to another approved task, in a period that is not billed.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('manage-group-tasks', WorkHoursServiceProvider::KEY, 'Manage a group\'s tasks', 'Every group\'s tasks, or those of a current group one is a member of.', true, objectRule: true),
            new AbilityDefinition('withdraw-entry', WorkHoursServiceProvider::KEY, 'Withdraw an entry', 'Any current entry, or one\'s own online entry while its date can still be recorded.', true, objectRule: true),
            new AbilityDefinition('check-board-job', WorkHoursServiceProvider::KEY, 'Check a board job', 'The group\'s managers, never the person who did the job.', true, objectRule: true),
            new AbilityDefinition('withdraw-board-job', WorkHoursServiceProvider::KEY, 'Withdraw a board job', 'Its poster, or the group\'s managers.', true, objectRule: true),
            new AbilityDefinition('view-board-photo', WorkHoursServiceProvider::KEY, 'See a board photo', 'The group\'s managers, the person who did the job, and whoever sees every photo.', false, objectRule: true),
        );

        // A group's current members with manage-wh-member-tasks (a convenor is a member too), and whoever has
        // manage-any-group-tasks for any group. Under a withdrawn group only the latter are left, to settle its
        // existing tasks and jobs; new tasks, projects and jobs under it are refused where they are added, not here.
        Gate::define('manage-group-tasks', function (Contact $user, Group $group) {
            if (Gate::forUser($user)->allows('manage-any-group-tasks')) {
                return true;
            }
            if ($group->withdrawn_at !== null || Gate::forUser($user)->denies('manage-wh-member-tasks')) {
                return false;
            }

            return self::isMember($user, $group);
        });

        // Whoever has withdraw-any-entry may withdraw any entry; anyone else who records their own hours only
        // their own online entries (they did the work or entered it) while the work date can still be recorded.
        Gate::define('withdraw-entry', function (Contact $user, Entry $entry) {
            if ($entry->withdrawn_at !== null) {
                return false;
            }
            if (Gate::forUser($user)->allows('withdraw-any-entry')) {
                return true;
            }
            if ($entry->paper_sheet_id !== null || Gate::forUser($user)->denies('record-own-hours')) {
                return false;
            }
            // A board claim is taken back only through the board ("not finished"), never withdrawn by its claimer.
            // A claim is always an entry on its job's board task, so the task says it.
            if ($entry->task?->is_board) {
                return false;
            }
            $own = (int) $entry->entered_by === $user->id
                || ($user->withdrawn_at === null && (int) $entry->worker_contact_id === $user->id);

            return $own && app(RecordingWindow::class)->allows(CarbonImmutable::parse($entry->work_date), CarbonImmutable::now());
        });
        // Checking a claimed board job (done or not finished): the group's managers, never the person
        // who did the job. When the job's doer is the group's only current member, nobody else in it could check
        // it, so check-wh-lone-member-jobs may.
        Gate::define('check-board-job', function (Contact $user, BoardJob $job) {
            if (self::didJob($user, $job) || Gate::forUser($user)->denies('use-board')) {
                return false;
            }
            $job->loadMissing('task.project.group');
            $group = $job->task->project->group;
            if (Gate::forUser($user)->allows('manage-group-tasks', $group)) {
                return true;
            }

            return $group->withdrawn_at === null
                && Gate::forUser($user)->allows('check-wh-lone-member-jobs')
                && $job->taken_by_contact_id !== null
                && self::isLoneMember((int) $job->taken_by_contact_id, $group);
        });

        // Withdrawing a board job: its poster, or the group's managers; only someone who uses the board.
        Gate::define('withdraw-board-job', function (Contact $user, BoardJob $job) {
            if (Gate::forUser($user)->denies('use-board')) {
                return false;
            }
            if ((int) $job->posted_by === $user->id) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('manage-group-tasks', $job->task->project->group);
        });

        // A board job's claim photo: the group's managers, whoever sees every photo, and the claimer.
        Gate::define('view-board-photo', function (Contact $user, BoardJob $job) {
            if (self::didJob($user, $job) || Gate::forUser($user)->allows('view-any-board-photo')) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('manage-group-tasks', $job->task->project->group);
        });
    }

    private static function groups(): Groups
    {
        return app(Groups::class);
    }

    private static function isMember(Contact $user, Group $group): bool
    {
        if ($user->withdrawn_at !== null) {
            return false;
        }

        return self::groups()->isMember($user->id, $group);
    }

    /** Whether the person is the group's only current member: nobody else could check what they did. */
    private static function isLoneMember(int $contactId, Group $group): bool
    {
        return self::groups()->memberIds($group) === [$contactId];
    }

    /** Whether the user is the person who took (and so did) the board job. */
    private static function didJob(Contact $user, BoardJob $job): bool
    {
        return $job->taken_by_contact_id !== null && (int) $job->taken_by_contact_id === $user->id;
    }
}
