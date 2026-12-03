<?php

namespace Modules\Core\Logins;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Mail\Invitation;

/**
 * Creates a log-in with a random password, writes the audit entry, and sends
 * the one-time invitation link. A failed mail is audited and reported, never thrown.
 */
class InviteUser
{
    /** @return array{0: User, 1: bool} the new log-in, and whether the invitation mail went out */
    public function __invoke(string $name, string $email, AccessLevel $level, User $inviter): array
    {
        $user = DB::transaction(function () use ($name, $email, $level, $inviter) {
            $user = new User;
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

        return [$user, $this->send($user, $inviter)];
    }

    /** Sends the one-time link now. A failure is audited, never thrown. */
    public function send(User $user, User $inviter): bool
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
