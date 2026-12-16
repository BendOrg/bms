<?php

namespace Modules\WorkHours\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\WorkHours\Entries\RecordEntry;
use Modules\WorkHours\Models\BoardJob;

/**
 * Tells a convenor that someone claimed a board job, so the group can check it: done, or not
 * finished yet.
 */
class BoardJobClaimed extends Mailable
{
    use SerializesModels;

    public function __construct(public BoardJob $job)
    {
        $job->loadMissing('task.project.group', 'taker', 'claimEntry');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Job claimed: '.$this->job->task->name);
    }

    public function content(): Content
    {
        $entry = $this->job->claimEntry;

        return new Content(markdown: 'workhours::mail.board-job-claimed', with: [
            'jobName' => $this->job->task->name,
            'group' => $this->job->task->project->group->label(),
            'claimer' => $this->job->taker?->name ?? 'Someone',
            'finished' => $entry?->work_date->format('j F Y'),
            'hours' => $entry === null ? null : RecordEntry::number($entry->hours),
            'estimate' => $this->job->est_hours === null ? null : RecordEntry::number($this->job->est_hours),
            'url' => url('/work-hours/board#job-'.$this->job->id),
        ]);
    }
}
