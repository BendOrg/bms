<?php

namespace Modules\Core\Security;

use RuntimeException;

/** A Turnstile key is missing from .env, so nobody can log in until it is set (#78). */
class TurnstileNotConfigured extends RuntimeException
{
    /** Stops when either key is missing, naming the missing one. */
    public static function check(): void
    {
        foreach (['turnstile_site_key' => 'TURNSTILE_SITE_KEY', 'turnstile_secret_key' => 'TURNSTILE_SECRET_KEY'] as $config => $name) {
            $value = config('bms.'.$config);
            if (! is_string($value) || trim($value) === '') {
                throw new self("{$name} is not set in this server's .env, so log-in is switched off. Someone with access to the server has to add the Cloudflare Turnstile keys (see docs/new-cpanel-account.md, step 6).");
            }
        }
    }
}
