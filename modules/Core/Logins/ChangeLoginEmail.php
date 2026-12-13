<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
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
 * again, at the new address. A failed notice or invitation is audited, never thrown.
 */
class ChangeLoginEmail
{
    /** True when the last call tried to send a new invitation and it did not go out. Set after the commit, so read it once the outer transaction is done. */
    public bool $resendFailed = false;

    public function __invoke(Contact $user, string $newEmail, Contact $actor): void
    {
        $this->resendFailed = false;
        $new = Str::lower(trim($newEmail));
        $old = $user->email;
        if (Str::lower($old) === $new) {
            return;
        }
        // Only another log-in counts: contacts without one may share the address.
        if ($user->hasLogin() && LoginEmailRule::loginWithEmail($new, $user->id) !== null) {
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        try {
            DB::transaction(function () use ($user, $new, $old, $actor) {
                $user->email = $new;
                $user->save();
                AuditTrail::record('core', 'email_change', "{$actor->auditRef()} changed {$user->auditRef()}'s log-in email.", $user, ['email' => '{old}'], ['email' => '{new}'],
                    ['old' => ['contact' => $user->id, 'value' => (string) $old], 'new' => ['contact' => $user->id, 'value' => (string) $new]]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another log-in took the address between the check and the save.
            $user->email = $old;
            throw ValidationException::withMessages(['email' => "Another log-in already uses {$new}."]);
        }

        // After commit, so a change that rolls back tells nobody.
        DB::afterCommit(function () use ($user, $old, $new, $actor) {
            try {
                Mail::to($old)->send(new LoginEmailChanged($user->name, $new));
            } catch (\Throwable $e) {
                AuditTrail::record('core', 'email_notice_failed', 'Email-change notice to {old} failed ('.$e::class.').', $user,
                    personal: ['old' => ['contact' => $user->id, 'value' => (string) $old]]);
            }

            // An invitation that went to a mistyped address is sent again to the corrected one.
            if ($user->hasLogin() && $user->active && $user->withdrawn_at === null && $user->password_set_at === null) {
                if (app(InviteUser::class)->send($user, $actor)) {
                    $user->invited_at = now();
                    $user->save();
                    AuditTrail::record('core', 'invite_resent', "{$actor->auditRef()} sent {$user->auditRef()} ({email}) a new invitation.", $user,
                        personal: ['email' => ['contact' => $user->id, 'value' => (string) $user->email]]);
                } else {
                    $this->resendFailed = true;
                }
            }
        });
    }
}
