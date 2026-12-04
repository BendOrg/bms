<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Modules\WorkHours\Models\Task;

/** Tells a convenor that someone added a task to their group's list, or posted a job on its job board. */
class TaskAdded extends Mailable
{
    public function __construct(public Task $task)
    {
        $task->loadMissing('project.group', 'addedBy', 'boardJob');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->task->is_board ? 'New board job for ' : 'New task for ').$this->task->project->group->label().': '.$this->task->name);
    }

    public function content(): Content
    {
        return new Content(markdown: 'workhours::mail.task-added', with: [
            'taskName' => $this->task->name,
            'group' => $this->task->project->group->label(),
            'project' => $this->task->project->name,
            'scope' => $this->task->scope,
            'addedBy' => $this->task->addedBy?->name ?? 'Someone',
            'board' => $this->task->is_board,
            'url' => $this->task->is_board && $this->task->boardJob !== null
                ? url('/work-hours/board#job-'.$this->task->boardJob->id)
                : url('/work-hours/tasks#task-'.$this->task->id),
        ]);
    }
}
