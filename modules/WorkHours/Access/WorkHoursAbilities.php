<?php

namespace Modules\WorkHours\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;

class WorkHoursAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('record-own-hours', 'workhours', 'Record my own hours', 'Record hours one worked, and withdraw one\'s own entries while their date can still be recorded.', true, selfService: true),
            new AbilityDefinition('record-for-others', 'workhours', 'Record hours for others', 'Record hours that someone else worked.', true),
            new AbilityDefinition('add-task', 'workhours', 'Add tasks', 'Add a task to a group\'s project, for its convenors to approve.', true, selfService: true),
            new AbilityDefinition('use-board', 'workhours', 'Use the job board', 'Post, take, give back and claim jobs on the job board.', true, selfService: true),
            new AbilityDefinition('manage-any-group-tasks', 'workhours', 'Manage every group\'s tasks', 'Approve, decline and close tasks, and run projects and board jobs, for any group.', true),
            new AbilityDefinition('manage-convened-group-tasks', 'workhours', 'Manage tasks of groups one convenes', 'Approve, decline and close tasks, and run projects and board jobs, for a group one convenes.', true, selfService: true),
            new AbilityDefinition('review-tasks', 'workhours', 'Decline late tasks', 'Decline a task even after its hours can no longer be recorded.', true),
            new AbilityDefinition('receive-task-review-emails', 'workhours', 'Get emails about tasks with no convenor', 'Get the email about a new task when its group has no other convenor to ask.', false),
            new AbilityDefinition('check-convenor-board-jobs', 'workhours', 'Check convenors\' board jobs', 'Check a board job that a convenor of its own group did.', true),
            new AbilityDefinition('view-any-board-photo', 'workhours', 'See every board photo', 'See the photo sent with any claimed board job.', false),
            new AbilityDefinition('view-wh-periods', 'workhours', 'See hours periods', 'See each period\'s hours, the shortfall list and possible doubles.', false),
            new AbilityDefinition('bill-wh-periods', 'workhours', 'Mark periods billed', 'Mark an ended period billed once its invoices are entered, which stores the shortfall list and stops its figures changing, and withdraw that mark.', true),
            new AbilityDefinition('keep-doubles', 'workhours', 'Keep possible doubles', 'Mark possible double entries as looked at and kept.', true),
            new AbilityDefinition('view-wh-reports', 'workhours', 'See GM reports', 'See the work-hours reports for the general meeting.', false),
            new AbilityDefinition('view-exemptions', 'workhours', 'See exemptions', 'See who is exempt from work hours, and why.', false),
            new AbilityDefinition('manage-exemptions', 'workhours', 'Manage exemptions', 'Add and withdraw exemptions from work hours.', true),
            new AbilityDefinition('manage-paper-sheets', 'workhours', 'Enter paper sheets', 'Enter, check and withdraw handed-in paper sheets, and print anyone\'s sheet.', true),
            new AbilityDefinition('withdraw-any-entry', 'workhours', 'Withdraw any entry', 'Withdraw anyone\'s hours entry, whenever it was worked.', true),
            new AbilityDefinition('manage-group-tasks', 'workhours', 'Manage a group\'s tasks', 'Every group\'s tasks, or those of a current group one convenes.', true, objectRule: true),
            new AbilityDefinition('withdraw-entry', 'workhours', 'Withdraw an entry', 'Any current entry, or one\'s own online entry while its date can still be recorded.', true, objectRule: true),
            new AbilityDefinition('check-board-job', 'workhours', 'Check a board job', 'The group\'s managers, never the person who did the job.', true, objectRule: true),
            new AbilityDefinition('withdraw-board-job', 'workhours', 'Withdraw a board job', 'Its poster, or the group\'s managers.', true, objectRule: true),
            new AbilityDefinition('view-board-photo', 'workhours', 'See a board photo', 'The group\'s managers, the person who did the job, and whoever sees every photo.', false, objectRule: true),
        );

        // A group's current convenors (the membership role) with manage-convened-group-tasks, and whoever has
        // manage-any-group-tasks for any group. Under a withdrawn group only the latter are left, to settle its
        // existing tasks and jobs; new tasks, projects and jobs under it are refused where they are added, not here.
        Gate::define('manage-group-tasks', function (Contact $user, Group $group) {
            if (Gate::forUser($user)->allows('manage-any-group-tasks')) {
                return true;
            }
            if ($group->withdrawn_at !== null || Gate::forUser($user)->denies('manage-convened-group-tasks')) {
                return false;
            }

            return self::convenes($user, $group);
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
        // who did the job. When a convenor of the group did it, check-convenor-board-jobs may check it too.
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
                && Gate::forUser($user)->allows('check-convenor-board-jobs')
                && $job->taken_by_contact_id !== null
                && GroupMembership::query()
                    ->where('contact_id', $job->taken_by_contact_id)
                    ->where('group_id', $group->id)
                    ->where('group_role', 'convenor')
                    ->whereNull('withdrawn_at')
                    ->exists();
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

    private static function convenes(Contact $user, Group $group): bool
    {
        if ($user->withdrawn_at !== null) {
            return false;
        }

        return GroupMembership::query()
            ->where('contact_id', $user->id)
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at')
            ->exists();
    }

    /** Whether the user is the person who took (and so did) the board job. */
    private static function didJob(Contact $user, BoardJob $job): bool
    {
        return $job->taken_by_contact_id !== null && (int) $job->taken_by_contact_id === $user->id;
    }
}
