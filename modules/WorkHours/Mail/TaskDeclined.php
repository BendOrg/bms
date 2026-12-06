<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Task;

/** Tells someone with hours on a task that the group declined it. */
class TaskDeclined extends Mailable
{
    /** $for is the person the hours were for, when the mail goes to their carer instead of to them. */
    public function __construct(public Task $task, public ?Contact $for = null)
    {
        $task->loadMissing('project.group');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Task declined: '.$this->task->name);
    }

    public function content(): Content
    {
        return new Content(markdown: 'workhours::mail.task-declined', with: [
            'taskName' => $this->task->name,
            'group' => $this->task->project->group->label(),
            'project' => $this->task->project->name,
            'note' => (string) $this->task->note,
            'forName' => $this->for?->name,
            'url' => $this->for === null ? url('/work-hours') : url('/work-hours?person='.$this->for->id),
        ]);
    }
}
