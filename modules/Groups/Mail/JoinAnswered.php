<?php

namespace Modules\Groups\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Mail\GreetsRecipient;
use Modules\Groups\Models\Group;

/** Tells the person who asked to join a group that they are in, or that the request was refused, with the note (#369). */
class JoinAnswered extends Mailable
{
    use GreetsRecipient, SerializesModels;

    /** @param  string|null  $onBehalfOf  the first name of the person who asked, when this goes to someone who looks after them */
    public function __construct(public Group $group, public bool $accepted, public ?string $note = null, public ?string $onBehalfOf = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->accepted
            ? 'You are in '.$this->group->label()
            : 'Your request to join '.$this->group->label());
    }

    public function content(): Content
    {
        return new Content(markdown: 'groups::mail.join-answered', with: [
            'name' => $this->recipientName(),
            // `accepted` and `note` reach the view as public properties, which win over a name given here (#452).
            'groupName' => $this->group->label(),
            'who' => $this->onBehalfOf ?? 'You',
            'url' => url(route('groups.show', $this->group->id, false)),
        ]);
    }
}
