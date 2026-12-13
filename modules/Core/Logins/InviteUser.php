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
     * Creates the contact with its log-in and the audit entry, without sending anything.
     * An email another contact took meanwhile is refused as a validation error, as the callers' checks are.
     */
    public function create(string $firstName, string $lastName, string $email, Contact $inviter): Contact
    {
        $user = new Contact;
        $user->first_name = $firstName;
        $user->last_name = $lastName;
        $user->email = $email;

        return $this->giveLogin($user, $inviter);
    }

    /**
     * Gives a contact (new or existing, with an email) a log-in of the kind (a user unless told otherwise) and
     * writes the audit entry, without sending anything. A caller sends the invitation with send() once its
     * transaction has committed. Callers check that the inviter is a system admin.
     */
    public function giveLogin(Contact $user, Contact $inviter, LoginKind $kind = LoginKind::User): Contact
    {
        if ($user->isOrganisation()) {
            throw new InvalidArgumentException('An organisation contact cannot have a log-in.');
        }
        $email = (string) $user->email;

        try {
            return DB::transaction(function () use ($user, $kind, $inviter) {
                $user->password = Str::random(64);
                $user->login = $kind;
                $user->active = true;
                $user->invited_at = now();
                $user->save();

                AuditTrail::record('core', 'invite', "{$inviter->name} invited {$user->name} ({$user->email}) as {$kind->label()}.", $user, null, [
                    'email' => $user->email,
                    'login' => $kind->value,
                ]);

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
            Mail::to($user->email)->send(new Invitation($user->name, $inviter->name, $url, (int) config('bms.password_link_days')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'invite_mail_failed', "Invitation mail to {$user->email} failed (".$e::class.').', $user);

            return false;
        }
    }
}
