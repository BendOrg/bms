<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Mail\LoginEmailChanged;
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

    public function __construct(private readonly InviteUser $invite) {}

    public function __invoke(Contact $user, string $newEmail, Contact $actor): void
    {
        $this->change($user, $newEmail, $actor, null, null);
    }

    /**
     * The person opened the link mailed to the new address (#155): the log-in moves, and the new address is
     * the one they are known to read (#319). LoginEmailChange checks the link first.
     */
    public function confirmedByPerson(Contact $user, string $newEmail): void
    {
        $this->change($user, $newEmail, $user, null, null, confirmed: true);
    }

    /**
     * The person confirmed, with their password, the move a system admin asked for (#316): the log-in moves,
     * the entry keeps the admin's reason as the person's own text, every session of theirs ends, and the old
     * address is told. LoginEmailChange checks the link and the password first.
     */
    public function confirmedAdminRequest(Contact $user, string $newEmail, int $adminId, string $reason): void
    {
        $this->change($user, $newEmail, $user, trim($reason),
            "{$user->auditRef()} confirmed the change of their log-in email that {contact:{$adminId}} asked for as system admin: {reason}", confirmed: true);
        EndSessions::for($user);
    }

    private function change(Contact $user, string $newEmail, Contact $actor, ?string $reason, ?string $reasonSummary, bool $confirmed = false): void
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
            DB::transaction(function () use ($user, $new, $old, $actor, $reason, $reasonSummary, $confirmed) {
                $user->email = $new;
                if ($confirmed) {
                    $user->confirmed_email = $new;
                }
                $user->save();
                $personal = AuditTrail::contactEmailSlot($user, 'old', (string) $old) + AuditTrail::contactEmailSlot($user, 'new', $new);
                $after = ['email' => '{new}'];
                $summary = "{$actor->auditRef()} changed {$user->auditRef()}'s log-in email.";
                if ($reason !== null) {
                    // Typed text, kept in a slot of the person's so it is wiped with them.
                    $personal['reason'] = ['contact' => (int) $user->id, 'value' => AuditTrail::freeText($reason)];
                    $after['reason'] = '{reason}';
                    $summary = (string) $reasonSummary;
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
            $this->notify($user, 'old', (string) $old, new LoginEmailChanged((string) $user->getAttribute('name'), $new, reason: $reason));

            // An invitation that went to a mistyped address is sent again to the corrected one.
            if ($user->hasLogin() && $user->active && $user->withdrawn_at === null && $user->password_set_at === null) {
                if ($this->invite->send($user, $actor)) {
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
