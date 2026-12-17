<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Goes to the new address a system admin asked to move a log-in to (#316): the log-in moves there only
 * once its owner opens this link and types their password (and two-step code).
 */
class ConfirmAdminLoginEmail extends Mailable
{
    public function __construct(
        public string $name,
        public string $url,
        public int $hours,
        /** The reason the system admin gave. */
        public string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your new Bend BMS log-in email');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.confirm-admin-login-email');
    }
}
