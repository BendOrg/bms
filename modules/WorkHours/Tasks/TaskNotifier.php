<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\Access;
use Modules\Core\Access\LoginKind;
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
     * The log-ins of the group's current convenors, leaving out $except; when that leaves
     * nobody, those who hold receive-task-review-emails instead (group members, never a
     * system admin as such).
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
            ->whereIn('id', app(Access::class)->holders('receive-task-review-emails')->modelKeys())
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

    /**
     * One mail per person, however many lines and roles they have on the task. Each says whose hours
     * they were: the reader's own, ones they worked that counted for someone else, or those of someone
     * they look after (whose notices come to their carers when they have no email).
     */
    public function declined(Task $task): void
    {
        $task->loadMissing('project.group');

        $entries = $task->entries()->whereNull('withdrawn_at')->get(['worker_contact_id', 'credit_contact_id']);
        $ids = $entries->flatMap(fn ($entry) => [$entry->worker_contact_id, $entry->credit_contact_id])->filter()->unique()->values()->all();
        // Having a log-in does not matter here; it does for convenors, who are asked to act in BMS.
        $contacts = Contact::query()->whereIn('id', $ids)->whereNull('withdrawn_at')->get()->keyBy('id');

        /** @var array<int, array{to: Contact, own: bool, workedFor: array<int, Contact>, lookedAfter: array<int, Contact>}> $letters */
        $letters = [];
        $letter = function (Contact $to) use (&$letters): void {
            $letters[$to->id] ??= ['to' => $to, 'own' => false, 'workedFor' => [], 'lookedAfter' => []];
        };

        foreach ($entries as $entry) {
            $worker = $contacts->get($entry->worker_contact_id);
            $credit = $contacts->get($entry->credit_contact_id ?? $entry->worker_contact_id);
            foreach (array_filter([$worker, $credit]) as $person) {
                foreach ($person->mailTo() as $to) {
                    $letter($to);
                    if ($credit !== null && $to->id === $credit->id) {
                        // Hours that count for the reader, whoever worked them.
                        $letters[$to->id]['own'] = true;
                    } elseif ($credit !== null && $worker !== null && $to->id === $worker->id) {
                        $letters[$to->id]['workedFor'][$credit->id] = $credit;
                    } else {
                        $letters[$to->id]['lookedAfter'][$person->id] = $person;
                    }
                }
            }
        }

        foreach ($letters as $letter) {
            $to = $letter['to'];
            // Someone already named as having had the reader's work credited to them is not named twice.
            $lookedAfter = array_diff_key($letter['lookedAfter'], $letter['workedFor']);
            $pages = array_filter($letter['workedFor'] + $lookedAfter, fn (Contact $person) => $to->isCarerOf($person));
            $this->send($to, new TaskDeclined($task, $letter['own'], array_values($letter['workedFor']), array_values($lookedAfter), array_values($pages)), $task);
        }
    }

    /**
     * Convenors and the task reviewers are written to as themselves, and only while they can sign in to act.
     *
     * @return Builder<Contact> log-ins that are switched on and not withdrawn
     */
    private function reachable(): Builder
    {
        return Contact::query()->where('active', true)->whereNull('withdrawn_at')
            ->where('login', '!=', LoginKind::None->value)->orderBy('id');
    }

    private function send(Contact $user, Mailable $mail, Task $task): void
    {
        try {
            Mail::to($user)->send($mail);
        } catch (\Throwable $e) {
            AuditTrail::record('workhours', 'task_mail_failed', 'Task mail to {email} about task #'.$task->id.' failed ('.$e::class.').', $task,
                personal: ['email' => ['contact' => $user->id, 'value' => (string) $user->email]]);
        }
    }
}
