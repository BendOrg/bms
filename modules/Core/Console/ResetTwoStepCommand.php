<?php

namespace Modules\Core\Console;

use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\TwoStep\ResetTwoStep;

class ResetTwoStepCommand extends Command
{
    protected $signature = 'bms:reset-two-step {email : The email of the log-in} {reason : Why it is reset}';

    protected $description = 'Reset a log-in\'s two-step log-in (recovery when no system admin can do it)';

    public function handle(ResetTwoStep $action): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $reason = trim((string) $this->argument('reason'));

        // The log-in with this email, through the index on login_email, else any contact with it, for the
        // message. The columns compare without regard to case (#163).
        $contact = Contact::current()->where('login_email', $email)->first()
            ?? Contact::current()->where('email', $email)->first();
        if ($contact === null) {
            $this->error("No contact has the email {$email}.");

            return self::FAILURE;
        }
        if (! $contact->hasLogin()) {
            $this->error("{$contact->name} has no log-in.");

            return self::FAILURE;
        }
        if (TwoStepLogin::currentFor($contact) === null) {
            $this->error("{$contact->name} has no two-step log-in to reset.");

            return self::FAILURE;
        }
        if ($reason === '' || mb_strlen($reason) > 200) {
            $this->error('Give a reason of up to 200 characters.');

            return self::FAILURE;
        }

        try {
            $action->reset($contact, null, $reason);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$contact->name}'s two-step log-in was reset. They set it up again at their next log-in.");

        return self::SUCCESS;
    }
}
