<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use RuntimeException;

/**
 * Makes the first log-in on an empty system, such as production after `migrate:fresh`,
 * where every seeder refuses. The first log-in is a system admin. They get the usual invitation
 * and choose their own password, so no password is typed here or printed.
 */
class FirstLogin extends Command
{
    protected $signature = 'bms:first-login
        {email : The system admin\'s email; the invitation goes there}
        {first_name : Their first name}
        {last_name : Their last name}';

    protected $description = 'Create the first log-in on an empty system and email its invitation';

    public function handle(InviteUser $invite): int
    {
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
        if (Contact::query()->where('login', '!=', LoginKind::None->value)->exists()) {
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
        // with no log-in yet, nobody could ask for a link on Forgot your password?.
        $notSent = new RuntimeException('The invitation did not go out.');
        try {
            DB::transaction(function () use ($invite, $contact, $setUp, $notSent) {
                $invite->giveLogin($contact, $setUp, LoginKind::SystemAdmin);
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

        // On a new system there is no group yet; offer the seven starter groups so nobody builds them by hand.
        if (! AccessGroup::query()->exists() && $this->confirm('Create the starter access groups?', true)) {
            StarterGroups::ensureAll();
            $this->info('The seven starter access groups are made.');
        }

        $this->info("{$contact->name} is a system admin. The invitation went to {$contact->email}; they choose their password from it.");

        return self::SUCCESS;
    }
}
