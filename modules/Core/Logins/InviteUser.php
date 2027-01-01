<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginReinstatedElsewhere;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Pages\Format;
use Modules\Core\Support\BendDate;

/**
 * Creates a log-in with a random password, writes the audit entry, and sends
 * the invitation. A failed mail is audited and reported, never thrown. A log-in is
 * given back only at the address its owner last confirmed (#319).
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
    /**
     * Gives $user a log-in at their email. Where they last confirmed another address, only a system admin may,
     * for someone else, with a typed $elsewhereReason (#344): it is audited, and the confirmed address is told
     * after the commit. Without a reason it is refused (#319).
     */
    public function giveLogin(Contact $user, Contact $inviter, LoginKind $kind = LoginKind::User, array $groups = [], ?string $elsewhereReason = null): Contact
    {
        if ($user->isOrganisation()) {
            throw new InvalidArgumentException('An organisation contact cannot have a log-in.');
        }
        $elsewhereReason = $elsewhereReason === null ? '' : trim($elsewhereReason);
        $elsewhere = false;
        if (($refusal = self::notAtConfirmedEmail($user)) !== null) {
            if ($elsewhereReason === '') {
                throw ValidationException::withMessages(['login' => $refusal]);
            }
            if (! $inviter->exists || ! $inviter->actsAsSystemAdmin() || $inviter->is($user)) {
                throw new InvalidArgumentException('Only a system admin gives someone else\'s log-in at a new address, with a reason.');
            }
            $elsewhere = true;
        }
        $email = (string) $user->email;

        try {
            return DB::transaction(function () use ($user, $kind, $inviter, $groups, $elsewhere, $elsewhereReason) {
                $user->password = Str::random(64);
                $user->login = $kind;
                $user->active = true;
                $user->invited_at = now();
                $user->save();

                $keys = array_map(fn (AccessGroup $g) => $g->key, $groups);
                AuditTrail::record('core', 'invite', ($inviter->exists ? $inviter->auditRef() : 'BMS')." invited {$user->auditRef()} ({email}) as {$kind->label()}.", $user, null, [
                    'email' => '{email}',
                    'login' => $kind->value,
                    'groups' => $keys,
                ], AuditTrail::contactEmailSlot($user));
                // The inviter is BMS itself (null) when it is not a stored contact, as for bms:first-login.
                foreach ($groups as $group) {
                    $group->addMember($user, $inviter->exists ? $inviter : null);
                }
                if ($elsewhere) {
                    $this->reinstatedElsewhere($user, $inviter, $elsewhereReason);
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Another log-in already uses '.Str::lower($email).'.']);
        }
    }

    /**
     * Why the contact cannot be given a log-in at their email, or null when they can (#319). Someone who once
     * proved they read an address (confirmed_email) gets a log-in back only there: otherwise a system admin
     * could end the log-in, change the email to an address of their own and give the log-in back to it.
     * Once in, the person moves it themselves, or confirms a system admin's move with their password.
     */
    /** Audits a log-in given at an address other than the confirmed one, and tells that one after the commit (#344). */
    private function reinstatedElsewhere(Contact $user, Contact $admin, string $reason): void
    {
        $old = (string) $user->getAttribute('confirmed_email');
        $new = Str::lower(trim((string) $user->email));
        AuditTrail::record('core', 'login_reinstated_elsewhere',
            "{$admin->auditRef()} gave {$user->auditRef()}'s log-in back at {new}, not at {old}, which they last confirmed: {reason}",
            $user, ['confirmed_email' => '{old}'], ['email' => '{new}', 'reason' => '{reason}'],
            AuditTrail::contactEmailSlot($user, 'old', $old) + AuditTrail::contactEmailSlot($user, 'new', $new)
            // Typed text, kept in a slot of the person's so it is wiped with them.
            + AuditTrail::typedSlot($reason, (int) $user->id));

        // Mail goes out once the log-in has committed (rule 14); a notice that fails is audited, never thrown.
        DB::afterCommit(function () use ($user, $admin, $old, $new, $reason) {
            try {
                Mail::to($old)->send(new LoginReinstatedElsewhere((string) $user->getAttribute('name'), $new,
                    (string) $admin->getAttribute('name'), Format::dateLong(BendDate::now()), $reason));
            } catch (\Throwable $e) {
                AuditTrail::record('core', 'email_notice_failed', 'Notice to {old} of the log-in given at a new address failed ('.$e::class.').', $user,
                    personal: AuditTrail::contactEmailSlot($user, 'old', $old));
            }
        });
    }

    public static function notAtConfirmedEmail(Contact $user): ?string
    {
        $confirmed = $user->getAttribute('confirmed_email');
        if (! is_string($confirmed) || $confirmed === Str::lower(trim((string) $user->email))) {
            return null;
        }

        return "They last used their log-in at {$confirmed}. Give the log-in back at that address; once they are in, they can move it to a new one.";
    }

    /** Sends the invitation now. A failure is audited, never thrown. */
    public function send(Contact $user, Contact $inviter): bool
    {
        try {
            Mail::to($user->email)->send(new Invitation($user->name, $inviter->name, route('core.login')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'invite_mail_failed', 'Invitation mail to {email} failed ('.$e::class.').', $user,
                personal: AuditTrail::contactEmailSlot($user));

            return false;
        }
    }
}
