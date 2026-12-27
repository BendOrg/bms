<?php

namespace Modules\Core\Mail;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Str;

/**
 * Staging may hold the real roll during a review (#430), so it mails only the addresses listed in
 * BMS_STAGING_MAIL_TO and the operations address. This also decides who can log in: a person without a
 * password gets one only through a mailed link. It throws, rather than dropping the mail quietly, so that
 * the sender's own error handling runs and the trail never says that a mail was sent.
 */
final class StagingMail
{
    public function __construct(private readonly Application $app) {}

    public function handle(MessageSending $event): void
    {
        if (! $this->app->environment('staging')) {
            return;
        }

        $message = $event->message;
        $allowed = self::allowed();
        foreach ([...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] as $address) {
            if (! in_array(Str::lower($address->getAddress()), $allowed, true)) {
                // The address stays out of the message: it may end up in a log.
                throw new MailHeldBack('Staging mails only the addresses in BMS_STAGING_MAIL_TO, so this mail was not sent.');
            }
        }
    }

    /** @return list<string> The reviewers staging may mail, in lower case. */
    public static function reviewers(): array
    {
        return array_values(array_map(Str::lower(...), (array) config('bms.staging_mail_to')));
    }

    /** @return list<string> */
    private static function allowed(): array
    {
        return [...self::reviewers(), ...array_values(array_map(Str::lower(...), (array) config('bms.ops_email')))];
    }
}
