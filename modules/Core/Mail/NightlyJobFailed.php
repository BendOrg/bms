<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the operations address that a nightly job ended with a failure. It never carries the job's output, which may hold personal data. */
class NightlyJobFailed extends Mailable
{
    public function __construct(
        public string $job,
        public string $environment,
        public string $at,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "BMS nightly job failed: {$this->job} ({$this->environment})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.nightly-job-failed');
    }
}
