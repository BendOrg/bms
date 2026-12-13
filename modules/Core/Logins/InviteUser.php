<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * Creates a log-in with a random password, writes the audit entry, and sends
 * the one-time invitation link. A failed mail is audited and reported, never thrown.
 */
class InviteUser
{
    /** @return array{0: Contact, 1: bool} the new log-in, and whether the invitation mail went out */
    public function __invoke(string $firstName, string $lastName, string $email, Contact $inviter): array
    {
        $user = $this->create($firstName, $lastName, $email, $inviter);

        return [$user, $this->send($user, $inviter)];
    }

    /**
     * Creates the contact with its log-in, its access groups and the audit entry, without sending anything.
     * An email another contact took meanwhile is refused as a validation error, as the callers' checks are.
     *
     * @param  list<AccessGroup>  $groups
     */
    public function create(string $firstName, string $lastName, string $email, Contact $inviter, array $groups = []): Contact
    {
        $user = new Contact;
        $user->first_name = $firstName;
        $user->last_name = $lastName;
        $user->email = $email;

        return $this->giveLogin($user, $inviter, LoginKind::User, $groups);
    }

    /**
     * Gives a contact (new or existing, with an email) a log-in of the kind (a user unless told otherwise),
     * puts it into the access groups, and writes the audit entries, without sending anything. A caller sends
     * the invitation with send() once its transaction has committed. Callers check that the inviter is a
     * system admin and that the groups are current.
     *
     * @param  list<AccessGroup>  $groups
     */
    public function giveLogin(Contact $user, Contact $inviter, LoginKind $kind = LoginKind::User, array $groups = []): Contact
    {
        if ($user->isOrganisation()) {
            throw new InvalidArgumentException('An organisation contact cannot have a log-in.');
        }
        $email = (string) $user->email;

        try {
            return DB::transaction(function () use ($user, $kind, $inviter, $groups) {
                $user->password = Str::random(64);
                $user->login = $kind;
                $user->active = true;
                $user->invited_at = now();
                $user->save();

                $keys = array_map(fn (AccessGroup $g) => $g->key, $groups);
                AuditTrail::record('core', 'invite', "{$inviter->name} invited {$user->name} ({$user->email}) as {$kind->label()}.", $user, null, [
                    'email' => $user->email,
                    'login' => $kind->value,
                    'groups' => $keys,
                ]);
                // The inviter is BMS itself (null) when it is not a stored contact, as for bms:first-login.
                foreach ($groups as $group) {
                    $group->addMember($user, $inviter->exists ? $inviter : null);
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Another log-in already uses '.Str::lower($email).'.']);
        }
    }

    /** Sends the one-time link now. A failure is audited, never thrown. */
    public function send(Contact $user, Contact $inviter): bool
    {
        try {
            $token = Password::createToken($user);
            $url = route('password.set', ['token' => $token, 'email' => $user->email]);
            Mail::to($user->email)->send(new Invitation($user->name, $inviter->name, $url, (int) config('bms.password_link_hours')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'invite_mail_failed', "Invitation mail to {$user->email} failed (".$e::class.').', $user);

            return false;
        }
    }
}
