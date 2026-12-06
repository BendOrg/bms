<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\Contact;
use RuntimeException;

/**
 * Makes the first log-in on an empty system, such as production after `migrate:fresh`,
 * where every seeder refuses. The officer gets the usual invitation and chooses their
 * own password, so no password is typed here or printed.
 */
class FirstLogin extends Command
{
    protected $signature = 'bms:first-login
        {email : The officer\'s email; the invitation goes there}
        {first_name : Their first name}
        {last_name : Their last name}
        {level=treasurer : treasurer or secretary}';

    protected $description = 'Create the first log-in on an empty system and email its invitation';

    public function handle(InviteUser $invite): int
    {
        $level = AccessLevel::tryFrom(Str::lower((string) $this->argument('level')));
        if (! in_array($level, [AccessLevel::Treasurer, AccessLevel::Secretary], true)) {
            $this->error('The first log-in is a treasurer or a secretary.');

            return self::FAILURE;
        }

        $input = [
            'email' => Str::lower(trim((string) $this->argument('email'))),
            'first_name' => trim((string) $this->argument('first_name')),
            'last_name' => trim((string) $this->argument('last_name')),
        ];
        $validator = Validator::make($input, [
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        // Only for an empty system: once anyone can sign in, they give log-ins on the Contacts page.
        if (Contact::query()->where('access_level', '!=', AccessLevel::None->value)->exists()) {
            $this->error('BMS already has a log-in. Give further log-ins on the Contacts page.');

            return self::FAILURE;
        }

        $contact = new Contact;
        $contact->first_name = $input['first_name'];
        $contact->last_name = $input['last_name'];
        $contact->email = $input['email'];
        // Nobody is signed in yet, so the invitation and the audit entry name the set-up itself.
        $setUp = new Contact;
        $setUp->first_name = 'The BMS';
        $setUp->last_name = 'set-up';

        // A failed mail undoes the log-in, so the command can be run again once mail works:
        // nobody could send a new link otherwise.
        $notSent = new RuntimeException('The invitation did not go out.');
        try {
            DB::transaction(function () use ($invite, $contact, $level, $setUp, $notSent) {
                $invite->giveLogin($contact, $level, $setUp);
                if (! $invite->send($contact, $setUp)) {
                    throw $notSent;
                }
            });
            $sent = true;
        } catch (RuntimeException $e) {
            if ($e !== $notSent) {
                throw $e;
            }
            $sent = false;
        }
        if (! $sent) {
            $this->error("The invitation to {$contact->email} did not go out, so no log-in was made. Check the mail settings in .env, then run this again.");

            return self::FAILURE;
        }

        $this->info("{$contact->name} has a {$level->label()} log-in. The invitation went to {$contact->email}; they choose their password from it.");

        return self::SUCCESS;
    }
}
