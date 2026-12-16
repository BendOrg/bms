<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Mail\GreetsRecipient;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\Task;

/** Tells someone with hours on a task that the group declined it, saying whose hours they were. */
class TaskDeclined extends Mailable
{
    use GreetsRecipient, SerializesModels;

    /** @var Collection<int, Contact> */
    public Collection $workedFor;

    /** @var Collection<int, Contact> */
    public Collection $lookedAfter;

    /** @var Collection<int, Contact> */
    public Collection $pages;

    /**
     * The people are kept as model collections, so a queued mail holds their ids and not their
     * names and addresses (#204).
     *
     * @param  bool  $own  hours on the task count for the reader
     * @param  list<Contact>  $workedFor  people the reader's hours on it counted for
     * @param  list<Contact>  $lookedAfter  people the reader looks after who have hours on it
     * @param  list<Contact>  $pages  people whose hours page the reader can open
     */
    public function __construct(
        public Task $task,
        public bool $own = true,
        array $workedFor = [],
        array $lookedAfter = [],
        array $pages = [],
    ) {
        $task->loadMissing('project.group');
        $this->workedFor = new Collection($workedFor);
        $this->lookedAfter = new Collection($lookedAfter);
        $this->pages = new Collection($pages);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Task declined: '.$this->task->name);
    }

    public function content(): Content
    {
        $names = fn (Collection $people) => self::list($people->map(fn (Contact $person) => $person->name)->all());

        return new Content(markdown: 'workhours::mail.task-declined', with: [
            'name' => $this->recipientName(),
            'taskName' => $this->task->name,
            'group' => $this->task->project->group->label(),
            'project' => $this->task->project->name,
            'note' => (string) $this->task->note,
            'workedForNames' => $names($this->workedFor),
            'workedForOne' => $this->workedFor->count() === 1,
            'lookedAfterNames' => $names($this->lookedAfter),
            'myUrl' => url('/work-hours'),
            'hoursPages' => $this->pages->map(fn (Contact $person) => ['name' => $person->name, 'url' => url('/work-hours?person='.$person->id)])->all(),
        ]);
    }

    /** @param  list<string>  $names */
    private static function list(array $names): string
    {
        return count($names) < 2 ? ($names[0] ?? '') : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }
}
