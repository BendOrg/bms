<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells the operations address that the nightly check of the whole audit chain found a break, or personal text
 * wiped without a confirmed removal (#168). Its lines are the check's own: entry and contact numbers, never text.
 */
class AuditTrailBroken extends Mailable
{
    /** @param  list<string>  $lines */
    public function __construct(
        public array $lines,
        public string $environment,
        public string $at,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "BMS audit trail check found a problem ({$this->environment})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.audit-trail-broken');
    }
}
