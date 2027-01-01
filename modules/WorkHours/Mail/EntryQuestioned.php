<?php

namespace Modules\WorkHours\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Mail\GreetsRecipient;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\WorkHours\Models\EntryQuestion;
use Modules\WorkHours\Models\Task;

/** Asks the person who did the work (or the carer who answers for them) about a possible double (#452). */
class EntryQuestioned extends Mailable
{
    use GreetsRecipient, SerializesModels;

    public function __construct(public EntryQuestion $question, public Contact $answerer) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A question about recorded hours');
    }

    public function content(): Content
    {
        $this->question->loadMissing(['entry.worker', 'entry.task.project.group.parent', 'askedBy']);
        $entry = $this->question->entry;
        /** @var Task $task */
        $task = $entry->task;
        $own = $entry->worker_contact_id === $this->answerer->id;

        return new Content(markdown: 'workhours::mail.entry-questioned', with: [
            'name' => $this->recipientName(),
            'askedBy' => $this->question->askedBy->getAttribute('name'),
            'whose' => $own ? 'your hours' : 'the hours of '.$entry->worker->getAttribute('name'),
            'line' => Format::hours($entry->hoursValue()).' h on '.Format::dateLong(CarbonImmutable::parse($entry->work_date)).': '.$task->path(),
            // Not `question`: the public property of that name would win (#452).
            'asked' => $this->question->question,
            'url' => route('wh.my-hours', $own ? [] : ['person' => $entry->worker_contact_id]),
        ]);
    }
}
