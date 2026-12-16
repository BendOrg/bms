<?php

namespace Modules\Core\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Asks Cloudflare whether the Turnstile token from the form is good (#78). Cloudflare also
 * judges an empty token, so the rule runs even when the field is missing.
 */
class Turnstile implements ValidationRule
{
    public bool $implicit = true;

    public const FIELD = 'cf-turnstile-response';

    private const URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function __construct(private ?string $ip) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        TurnstileNotConfigured::check();
        $secret = config('bms.turnstile_secret_key');

        try {
            $answer = Http::asForm()->timeout(10)->post(self::URL, [
                'secret' => $secret,
                'response' => is_string($value) ? $value : '',
                'remoteip' => $this->ip,
            ]);
        } catch (ConnectionException) {
            $fail('The robot check could not be reached. Please try again in a minute.');

            return;
        }

        if ($answer->json('success') !== true) {
            $fail('The robot check did not pass. Please try again.');

            return;
        }

        // A token solved on another site does not count. Cloudflare's test keys answer for a made-up host,
        // and production refuses those keys, so the host is checked only with real keys (#159).
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! TurnstileNotConfigured::isTestKey((string) $secret) && Str::lower((string) $answer->json('hostname')) !== Str::lower((string) $host)) {
            $fail('The robot check did not pass. Please try again.');
        }
    }
}
