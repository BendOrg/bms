<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Mail\LoginEmailNowHere;
use Modules\Core\Models\Contact;

/**
 * Changes a log-in's email, audits it, and tells the old address once the change has committed. Refuses an email
 * another log-in uses. A log-in that is switched on, not withdrawn and has no password yet also gets its invitation
 * again, at the new address. A failed notice or invitation is audited, never thrown. Saving the new email ends the
 * person's sessions (Contact, #154).
 */
class ChangeLoginEmail
{
    /** True when the last call tried to send a new invitation and it did not go out. Set after the commit, so read it once the outer transaction is done. */
    public bool $resendFailed = false;

    public function __invoke(Contact $user, string $newEmail, Contact $actor): void
    {
        $this->change($user, $newEmail, $actor, null);
    }

    /**
     * A system admin moves someone else's log-in, also after they have set a password (#313). It takes effect at
     * once; the reason goes into the audit entry, and both the old and the new address are told.
     */
    public function byAdmin(Contact $user, string $newEmail, Contact $admin, string $reason): void
    {
        if (! $admin->isSystemAdmin() || $admin->is($user)) {
            throw new InvalidArgumentException('Only a system admin moves a log-in email this way, and never their own.');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A system admin moving a log-in email gives a reason.');
        }
        $this->change($user, $newEmail, $admin, trim($reason));
    }

    private function change(Contact $user, string $newEmail, Contact $actor, ?string $reason): void
    {
        $this->resendFailed = false;
        $new = Str::lower(trim($newEmail));
        $old = $user->email;
        if (Str::lower((string) $old) === $new) {
            return;
        }
        // Only another log-in counts: contacts without one may share the address.
        if ($user->hasLogin() && LoginEmailRule::loginWithEmail($new, $user->id) !== null) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        try {
            DB::transaction(function () use ($user, $new, $old, $actor, $reason) {
                $user->email = $new;
                $user->save();
                $personal = AuditTrail::contactEmailSlot($user, 'old', (string) $old) + AuditTrail::contactEmailSlot($user, 'new', $new);
                $after = ['email' => '{new}'];
                $summary = "{$actor->auditRef()} changed {$user->auditRef()}'s log-in email.";
                if ($reason !== null) {
                    // Typed text, kept in a slot of the person's so it is wiped with them.
                    $personal['reason'] = ['contact' => (int) $user->id, 'value' => AuditTrail::freeText($reason)];
                    $after['reason'] = '{reason}';
                    $summary = "{$actor->auditRef()} changed {$user->auditRef()}'s log-in email as system admin: {reason}";
                }
                AuditTrail::record('core', 'email_change', $summary, $user, ['email' => '{old}'], $after, $personal);
            });
        } catch (UniqueConstraintViolationException) {
            // Another log-in took the address between the check and the save.
            $user->email = $old;
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        // After commit, so a change that rolls back tells nobody.
        DB::afterCommit(function () use ($user, $old, $new, $actor, $reason) {
            $name = $user->name;
            $this->notify($user, 'old', (string) $old, new LoginEmailChanged($name, $new, byAdmin: $reason !== null));
            if ($reason !== null) {
                $this->notify($user, 'new', $new, new LoginEmailNowHere($name));
            }

            // An invitation that went to a mistyped address is sent again to the corrected one.
            if ($user->hasLogin() && $user->active && $user->withdrawn_at === null && $user->password_set_at === null) {
                if (app(InviteUser::class)->send($user, $actor)) {
                    $user->invited_at = now();
                    $user->save();
                    AuditTrail::record('core', 'invite_resent', "{$actor->auditRef()} sent {$user->auditRef()} ({email}) a new invitation.", $user,
                        personal: AuditTrail::contactEmailSlot($user));
                } else {
                    $this->resendFailed = true;
                }
            }
        });
    }

    /** Sends one notice; a failure is audited, never thrown. */
    private function notify(Contact $user, string $slot, string $address, Mailable $mail): void
    {
        try {
            Mail::to($address)->send($mail);
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'email_notice_failed', "Email-change notice to {{$slot}} failed (".$e::class.').', $user,
                personal: AuditTrail::contactEmailSlot($user, $slot, $address));
        }
    }
}
