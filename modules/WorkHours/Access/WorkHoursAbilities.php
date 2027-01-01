<?php

namespace Modules\WorkHours\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Models\Contact;
use Modules\Groups\Api\Groups;
use Modules\Groups\Models\Group;
use Modules\WorkHours\Entries\EntryAnswerers;
use Modules\WorkHours\Entries\RecordingWindow;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\WorkHoursServiceProvider;

class WorkHoursAbilities
{
    public static function register(AbilityRegistry $registry): void
    {
        $registry->add(
            new AbilityDefinition('record-own-hours', WorkHoursServiceProvider::KEY, 'Record my own hours', 'Record hours one worked, and edit or withdraw one\'s own entries while their date can still be recorded.', true, selfService: true),
            new AbilityDefinition('record-for-others', WorkHoursServiceProvider::KEY, 'Record hours for others', 'Record hours that someone else worked.', true),
            new AbilityDefinition('add-task', WorkHoursServiceProvider::KEY, 'Add tasks', 'Add a task to a group\'s project.', true, selfService: true),
            new AbilityDefinition('use-board', WorkHoursServiceProvider::KEY, 'Use the job board', 'Post and take jobs on the job board, give them back and mark them completed.', true, selfService: true),
            new AbilityDefinition('manage-any-group-tasks', WorkHoursServiceProvider::KEY, 'Manage every group\'s tasks', 'Run projects and board jobs, and close and reopen tasks and projects, for any group.', true),
            new AbilityDefinition('manage-wh-member-tasks', WorkHoursServiceProvider::KEY, 'Manage tasks of groups one belongs to', 'Run projects and board jobs for a group one is a current member of. Its convenor, or for a team also the convenor of its focus group, closes and reopens its tasks and projects.', true, selfService: true),
            new AbilityDefinition('review-tasks', WorkHoursServiceProvider::KEY, 'Decline tasks', 'Decline any group\'s task, so its hours no longer count, and put a declined task back.', true),
            new AbilityDefinition('view-any-board-photo', WorkHoursServiceProvider::KEY, 'See every board photo', 'See the photo sent with any completed board job.', false),
            new AbilityDefinition('view-wh-periods', WorkHoursServiceProvider::KEY, 'See hours periods', 'See each period\'s hours, the shortfall list and possible doubles.', false),
            new AbilityDefinition('view-wh-households', WorkHoursServiceProvider::KEY, 'See who did what', 'See the tasks each household and each person did in a period, by name.', false, requires: ['view-wh-periods']),
            new AbilityDefinition('view-wh-billing', WorkHoursServiceProvider::KEY, 'See work hours billing', 'See what to invoice each payer for a period, and what organisations may invoice Bend for hours worked.', false, requires: ['view-wh-periods']),
            new AbilityDefinition('bill-wh-periods', WorkHoursServiceProvider::KEY, 'Mark periods billed', 'Mark an ended period billed once its invoices are entered, which stores the shortfall list and stops its figures changing, and withdraw that mark.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('manage-wh-org-deals', WorkHoursServiceProvider::KEY, 'Manage organisations\' work hours deals', 'Record and withdraw an organisation\'s deal to pool its lots\' work hours, on its contact page.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('keep-doubles', WorkHoursServiceProvider::KEY, 'Settle possible doubles', 'Accept possible double entries, or ask the person who did the work about one.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('view-wh-reports', WorkHoursServiceProvider::KEY, 'See the period overview', 'See what was owed and done in a period, by group, as shown at a general meeting. It names nobody.', false, selfService: true),
            new AbilityDefinition('view-wh-lot-hours', WorkHoursServiceProvider::KEY, 'See every household\'s hours', 'See the hours of every household and person on the lot pages. Without it, one sees only one\'s own household and the lots one owns.', false),
            new AbilityDefinition('view-exemptions', WorkHoursServiceProvider::KEY, 'See exemptions', 'See who is exempt from work hours, and why.', false),
            new AbilityDefinition('manage-exemptions', WorkHoursServiceProvider::KEY, 'Manage exemptions', 'Add and withdraw exemptions from work hours.', true, requires: ['view-exemptions']),
            new AbilityDefinition('manage-paper-sheets', WorkHoursServiceProvider::KEY, 'Enter paper sheets', 'Enter, check and withdraw handed-in paper sheets, and print anyone\'s sheet.', true),
            new AbilityDefinition('withdraw-any-entry', WorkHoursServiceProvider::KEY, 'Withdraw any entry', 'Withdraw an entry from a paper sheet or the job board, or one of a person who cannot log in to answer for it, whenever it was worked.', true),
            new AbilityDefinition('move-wh-entries', WorkHoursServiceProvider::KEY, 'Move entries to another task', 'Move anyone\'s entry to another open task, in a period that is not billed.', true, requires: ['view-wh-periods']),
            new AbilityDefinition('manage-group-tasks', WorkHoursServiceProvider::KEY, 'Manage a group\'s tasks', 'Every group\'s tasks, or those of a current group one is a member of.', true, objectRule: true),
            new AbilityDefinition('close-wh-tasks', WorkHoursServiceProvider::KEY, 'Close a group\'s tasks and projects', 'Every group\'s, or those of a current group one convenes or, for a team, whose focus group one convenes.', true, objectRule: true),
            new AbilityDefinition('withdraw-entry', WorkHoursServiceProvider::KEY, 'Withdraw an entry', 'An entry from paper, the job board or a person who cannot log in, one\'s own online entry while its date can still be recorded, or one\'s own entry that an officer asked about.', true, objectRule: true),
            new AbilityDefinition('answer-wh-entry', WorkHoursServiceProvider::KEY, 'Answer for an entry', 'The person who did the work, or a carer when they cannot log in, while an officer\'s question about it is open.', true, objectRule: true),
            new AbilityDefinition('correct-wh-entry', WorkHoursServiceProvider::KEY, 'Edit an entry', 'One\'s own online entry while its date can still be recorded, whoever may answer for it, or an officer for a person who cannot log in.', true, objectRule: true),
            new AbilityDefinition('withdraw-board-job', WorkHoursServiceProvider::KEY, 'Withdraw a board job', 'Its poster, or the group\'s managers.', true, objectRule: true),
            new AbilityDefinition('reopen-wh-job', WorkHoursServiceProvider::KEY, 'Reopen a completed job', 'Whoever did it, or those who close the group\'s tasks.', true, objectRule: true),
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

        // Closing and reopening tasks and projects is not for every member (#471): the group's convenor, for a team also
        // the convenor of its focus group, and whoever manages every group's tasks.
        Gate::define('close-wh-tasks', function (Contact $user, Group $group) {
            if (Gate::forUser($user)->allows('manage-any-group-tasks')) {
                return true;
            }
            if ($group->withdrawn_at !== null || $user->withdrawn_at !== null || Gate::forUser($user)->denies('manage-wh-member-tasks')) {
                return false;
            }

            return self::groups()->convenesOrAbove($user->id, $group);
        });

        // Answering an officer's question about an entry (#452): the person who did the work, or a carer when they
        // cannot log in, while the question is open.
        Gate::define('answer-wh-entry', fn (Contact $user, Entry $entry) => $entry->questions()->open()->exists()
            && EntryAnswerers::includes($entry->worker, $user));

        // Correcting withdraws the entry and records it again.
        Gate::define('correct-wh-entry', function (Contact $user, Entry $entry) {
            if (self::isWithdrawn($entry)) {
                return false;
            }

            return self::ownStillOpen($user, $entry) || Gate::forUser($user)->allows('answer-wh-entry', $entry) || self::settlesFor($user, $entry);
        });

        // An officer does not withdraw the hours of someone who can answer for them: they ask (#452). Left to an officer
        // are a slip in entering a paper sheet, hours on a job from the board, and the entries of someone who cannot log in. Anyone else
        // withdraws their own online entries (they did the work or entered it) while the work date can still be
        // recorded, and their own entry that an officer asked about.
        Gate::define('withdraw-entry', function (Contact $user, Entry $entry) {
            if (self::isWithdrawn($entry)) {
                return false;
            }
            if (Gate::forUser($user)->allows('withdraw-any-entry')
                && ($entry->paper_sheet_id !== null || self::isOnBoardJob($entry) || EntryAnswerers::of($entry->worker)->isEmpty())) {
                return true;
            }
            if (Gate::forUser($user)->allows('answer-wh-entry', $entry)) {
                return true;
            }

            return self::ownStillOpen($user, $entry);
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

        // A completed job goes back to whoever did it: they, or whoever closes the group's tasks, reopen it (#476).
        Gate::define('reopen-wh-job', function (Contact $user, BoardJob $job) {
            if (self::didJob($user, $job) && Gate::forUser($user)->allows('use-board')) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('close-wh-tasks', $job->task->project->group);
        });

        // A board job's photo: the group's managers, whoever sees every photo, and the person who did the job.
        Gate::define('view-board-photo', function (Contact $user, BoardJob $job) {
            if (self::didJob($user, $job) || Gate::forUser($user)->allows('view-any-board-photo')) {
                return true;
            }
            $job->loadMissing('task.project.group');

            return Gate::forUser($user)->allows('manage-group-tasks', $job->task->project->group);
        });
    }

    private static function isWithdrawn(Entry $entry): bool
    {
        return $entry->withdrawn_at !== null;
    }

    /**
     * An online entry the user worked or entered, while its date can still be recorded: theirs to correct or withdraw
     * (#462).
     */
    public static function ownStillOpen(Contact $user, Entry $entry): bool
    {
        if ($entry->paper_sheet_id !== null || Gate::forUser($user)->denies('record-own-hours')) {
            return false;
        }
        // Whoever typed it in puts a slip right too, but once an officer asked about it only the person may answer (#462).
        $own = ($user->withdrawn_at === null && (int) $entry->worker_contact_id === $user->id)
            || ((int) $entry->entered_by === $user->id && ! $entry->questions()->open()->exists());

        return $own && app(RecordingWindow::class)->allows(CarbonImmutable::parse($entry->work_date), CarbonImmutable::now());
    }

    private static function isOnBoardJob(Entry $entry): bool
    {
        return (bool) $entry->task?->is_board;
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

    /** Whether the user is the person who took (and so did) the board job. */
    private static function didJob(Contact $user, BoardJob $job): bool
    {
        return $job->taken_by_contact_id !== null && (int) $job->taken_by_contact_id === $user->id;
    }

    /** Whether an officer settles the entry, because nobody can log in to answer for it (#452). */
    private static function settlesFor(Contact $user, Entry $entry): bool
    {
        return Gate::forUser($user)->allows('withdraw-any-entry') && EntryAnswerers::of($entry->worker)->isEmpty();
    }
}
