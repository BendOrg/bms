<?php

namespace Modules\WorkHours\Tasks;

use Illuminate\Mail\Mailable;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Mail\SendWorkHoursMail;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Task;

/**
 * Emails the workers about a declined task.
 * A mail that fails is audited, never thrown: the task is saved either way.
 */
class TaskNotifier
{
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

    /** Puts the mail on the queue; it goes once the caller's transaction commits (#204). */
    private function send(Contact $user, Mailable $mail, Task $task): void
    {
        SendWorkHoursMail::dispatch($user, $mail, $task, 'task_mail_failed', 'Task mail to {email} about task #'.$task->id.' failed');
    }
}
