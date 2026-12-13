<?php

namespace Modules\Core\Logins;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Models\Contact;
use Throwable;

/**
 * Mails a one-time password link to a log-in that asked for one on the "Forgot your password?" page.
 * It runs from the queue, so the page answers the same whether or not an address has a log-in.
 */
class SendForgotLink implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $contactId) {}

    public static function windowKey(int $contactId): string
    {
        return 'forgot-link|'.$contactId;
    }

    /** @return array<string, array{contact: ?int, value: string}> */
    private static function emailSlot(Contact $contact): array
    {
        return ['email' => ['contact' => $contact->id, 'value' => (string) $contact->email]];
    }

    public function handle(): void
    {
        // Same conditions as logging in: the log-in may have been switched off since the request.
        $contact = Contact::query()
            ->whereKey($this->contactId)
            ->whereNull('withdrawn_at')
            ->where('login', '!=', LoginKind::None->value)
            ->where('active', true)
            ->first();

        if ($contact === null) {
            return;
        }

        try {
            $token = Password::createToken($contact);
            $url = route('password.set', ['token' => $token, 'email' => $contact->email]);
            Mail::to($contact->email)->send(new PasswordLink($contact->name, $url, (int) config('bms.password_link_hours')));
        } catch (Throwable $e) {
            Password::deleteToken($contact);
            Cache::forget(self::windowKey($contact->id));
            AuditTrail::record('core', 'password_link_failed', 'Forgot-password mail to {email} failed ('.$e::class.').', $contact, personal: self::emailSlot($contact));

            return;
        }

        AuditTrail::record('core', 'password_forgot_sent', 'A forgot-password link was sent to {email}.', $contact, personal: self::emailSlot($contact));
    }

    /** Anything that escapes handle() frees the 15-minute window, so the person can ask again, and leaves a trace. */
    public function failed(Throwable $e): void
    {
        Cache::forget(self::windowKey($this->contactId));
        $contact = Contact::query()->find($this->contactId);
        AuditTrail::record('core', 'password_link_failed', 'Forgot-password link for contact '.$this->contactId.' failed ('.$e::class.').', $contact);
    }
}
