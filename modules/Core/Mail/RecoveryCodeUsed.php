<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the owner of a log-in that one of its recovery codes was used to log in (#161). */
class RecoveryCodeUsed extends Mailable
{
    public function __construct(
        public string $name,
        public string $date,
        public int $left,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A recovery code was used to log in to Bend BMS');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.recovery-code-used');
    }
}
