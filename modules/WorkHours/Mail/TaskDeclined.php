<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Task;

/** Tells someone with hours on a task that the group declined it, saying whose hours they were. */
class TaskDeclined extends Mailable
{
    /**
     * @param  bool  $own  hours on the task count for the reader
     * @param  list<Contact>  $workedFor  people the reader's hours on it counted for
     * @param  list<Contact>  $lookedAfter  people the reader looks after who have hours on it
     * @param  list<Contact>  $pages  people whose hours page the reader can open
     */
    public function __construct(
        public Task $task,
        public bool $own = true,
        public array $workedFor = [],
        public array $lookedAfter = [],
        public array $pages = [],
    ) {
        $task->loadMissing('project.group');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Task declined: '.$this->task->name);
    }

    public function content(): Content
    {
        $names = fn (array $people) => self::list(array_map(fn (Contact $person) => $person->name, $people));

        return new Content(markdown: 'workhours::mail.task-declined', with: [
            'taskName' => $this->task->name,
            'group' => $this->task->project->group->label(),
            'project' => $this->task->project->name,
            'note' => (string) $this->task->note,
            'workedForNames' => $names($this->workedFor),
            'workedForOne' => count($this->workedFor) === 1,
            'lookedAfterNames' => $names($this->lookedAfter),
            'myUrl' => url('/work-hours'),
            'hoursPages' => array_map(fn (Contact $person) => ['name' => $person->name, 'url' => url('/work-hours?person='.$person->id)], $this->pages),
        ]);
    }

    /** @param  list<string>  $names */
    private static function list(array $names): string
    {
        return count($names) < 2 ? ($names[0] ?? '') : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }
}
