<?php

namespace Modules\Groups\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Mail\GreetsRecipient;
use Modules\Core\Models\Contact;
use Modules\Groups\Models\Group;

/** Tells those who answer requests that someone asked to join a group (#369). */
class JoinRequested extends Mailable
{
    use GreetsRecipient, SerializesModels;

    public function __construct(public Group $group, public Contact $person) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->person->getAttribute('name').' asks to join '.$this->group->label());
    }

    public function content(): Content
    {
        return new Content(markdown: 'groups::mail.join-requested', with: [
            'name' => $this->recipientName(),
            // Not `group` and `person`: the public properties of those names would win (#452).
            'groupName' => $this->group->label(),
            'personName' => $this->person->getAttribute('name'),
            'url' => url(route('groups.show', $this->group->id, false)),
        ]);
    }
}
