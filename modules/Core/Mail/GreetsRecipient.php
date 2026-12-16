<?php

namespace Modules\Core\Mail;

/**
 * For a mailable that is sent with Mail::to($contact) and greets the person by name (#231): the name
 * the first recipient was given, or null (rendered on its own, or sent to a bare address), which greets with "Hello,".
 */
trait GreetsRecipient
{
    protected function recipientName(): ?string
    {
        $name = $this->to[0]['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
