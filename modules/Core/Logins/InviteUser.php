<?php

namespace Modules\Core\Logins;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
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
    public function __invoke(string $name, string $email, AccessLevel $level, Contact $inviter): array
    {
        $user = $this->create($name, $email, $level, $inviter);

        return [$user, $this->send($user, $inviter)];
    }

    /**
     * Creates the log-in and its audit entry, without sending anything. A caller that links the log-in
     * to something else in its own transaction sends the invitation with send() once that has committed.
     * An email another log-in took meanwhile is refused as a validation error, as the callers' checks are.
     */
    public function create(string $name, string $email, AccessLevel $level, Contact $inviter): Contact
    {
        try {
            return DB::transaction(function () use ($name, $email, $level, $inviter) {
                $user = new Contact;
                $user->name = $name;
                $user->email = $email;
                $user->password = Str::random(64);
                $user->access_level = $level;
                $user->active = true;
                $user->invited_at = now();
                $user->save();

                AuditTrail::record('core', 'invite', "{$inviter->name} invited {$user->name} ({$user->email}) as {$level->label()}.", $user, null, [
                    'email' => $user->email,
                    'access_level' => $level->value,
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
