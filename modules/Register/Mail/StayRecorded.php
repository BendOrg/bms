<?php

namespace Modules\Register\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Mail\GreetsRecipient;
use Modules\Core\Pages\Format;
use Modules\Register\Models\Occupancy;

/** Asks a lot's owner to confirm a stay someone recorded for themselves there (#452). */
class StayRecorded extends Mailable
{
    use GreetsRecipient, SerializesModels;

    public function __construct(public Occupancy $stay) {}

    public function envelope(): Envelope
    {
        $this->stay->loadMissing(['contact', 'household.lot']);

        return new Envelope(subject: 'Please confirm a stay at Lot '.$this->stay->household->lot->getAttribute('lot_no'));
    }

    public function content(): Content
    {
        $this->stay->loadMissing(['contact', 'household.lot']);
        $lot = $this->stay->household->lot;

        return new Content(markdown: 'register::mail.stay-recorded', with: [
            'name' => $this->recipientName(),
            'who' => $this->stay->contact->getAttribute('name'),
            'role' => mb_strtolower($this->stay->roleLabel()),
            'lotNo' => $lot->getAttribute('lot_no'),
            'until' => Format::dateLong(CarbonImmutable::parse($this->stay->expected_until)),
            'url' => url(route('register.lots.show', $lot->getAttribute('id'), false)).'#stay-'.$this->stay->getKey(),
        ]);
    }
}
