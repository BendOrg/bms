<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\WorkHours\Mail\TaskAdded;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Task;

/**
 * Emails the convenors about a new task and the workers about a declined one.
 * A mail that fails is audited, never thrown: the task is saved either way.
 */
class TaskNotifier
{
    /**
     * The log-ins of the group's current convenors, leaving out $except; when that
     * leaves nobody, the Secretary's log-ins instead.
     *
     * @return Collection<int, Contact>
     */
    public function recipients(Group $group, Contact $except): Collection
    {
        $convenors = GroupMembership::query()
            ->select('contact_id')
            ->where('group_id', $group->id)
            ->where('group_role', 'convenor')
            ->whereNull('withdrawn_at');

        $users = $this->reachable()
            ->whereIn('id', $convenors)
            ->where('id', '!=', $except->id)
            ->get();

        if ($users->isNotEmpty()) {
            return $users;
        }

        return $this->reachable()
            ->where('access_level', AccessLevel::Secretary->value)
            ->where('id', '!=', $except->id)
            ->get();
    }

    public function added(Task $task): void
    {
        $task->loadMissing('project.group', 'addedBy');

        foreach ($this->recipients($task->project->group, $task->addedBy) as $user) {
            $this->send($user, new TaskAdded($task), $task);
        }
    }

    public function declined(Task $task): void
    {
        $task->loadMissing('project.group');

        $people = $task->entries()->whereNull('withdrawn_at')->get(['worker_contact_id', 'credit_contact_id'])
            ->flatMap(fn ($entry) => [$entry->worker_contact_id, $entry->credit_contact_id])
            ->filter()
            ->unique()
            ->values()
            ->all();

        // A notice about someone's own hours: it goes to them, or to their carers when they have no email.
        // Having a log-in does not matter here; it does for convenors, who are asked to act in BMS.
        $contacts = Contact::query()->whereIn('id', $people)->whereNull('withdrawn_at')->orderBy('id')->get();

        foreach ($contacts as $person) {
            foreach ($person->mailTo() as $recipient) {
                $this->send($recipient, new TaskDeclined($task, $recipient->id === $person->id ? null : $person), $task);
            }
        }
    }

    /**
     * Convenors and the Secretary are written to as themselves, and only while they can sign in to act.
     *
     * @return Builder<Contact> log-ins that are switched on and not withdrawn
     */
    private function reachable(): Builder
    {
        return Contact::query()->where('active', true)->whereNull('withdrawn_at')
            ->where('access_level', '!=', AccessLevel::None->value)->orderBy('id');
    }

    private function send(Contact $user, Mailable $mail, Task $task): void
    {
        try {
            Mail::to($user)->send($mail);
        } catch (\Throwable $e) {
            AuditTrail::record('workhours', 'task_mail_failed', 'Task mail to '.$user->email.' about task #'.$task->id.' failed ('.$e::class.').', $task);
        }
    }
}
