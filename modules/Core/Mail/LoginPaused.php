<?php

namespace Modules\Core\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells the owner of a log-in that too many wrong passwords paused it (#156). */
class LoginPaused extends Mailable
{
    public function __construct(public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Bend BMS log-in is paused for a while');
    }

    public function content(): Content
    {
        return new Content(markdown: 'core::mail.login-paused');
    }
}
