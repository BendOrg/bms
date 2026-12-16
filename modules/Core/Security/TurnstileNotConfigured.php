<?php

namespace Modules\Core\Security;

use RuntimeException;

/** A Turnstile key is missing from .env, or production has Cloudflare's test keys, so nobody can log in until it is fixed (#78, #159). */
class TurnstileNotConfigured extends RuntimeException
{
    /**
     * Stops when either key is missing, naming the missing one, and on production when either is one of
     * Cloudflare's published test keys (1x000…, 2x000…, 3x000…): those let every robot through, or none.
     */
    public static function check(): void
    {
        foreach (['turnstile_site_key' => 'TURNSTILE_SITE_KEY', 'turnstile_secret_key' => 'TURNSTILE_SECRET_KEY'] as $config => $name) {
            $value = config('bms.'.$config);
            if (! is_string($value) || trim($value) === '') {
                throw new self("{$name} is not set in this server's .env, so log-in is switched off. Someone with access to the server has to add the Cloudflare Turnstile keys (see docs/new-cpanel-account.md, step 6).");
            }
            if (app()->isProduction() && self::isTestKey($value)) {
                throw new self("{$name} in this server's .env is one of Cloudflare's test keys, which do not stop robots, so log-in is switched off. Someone with access to the server has to put in the site's own Turnstile keys (see docs/new-cpanel-account.md, step 6).");
            }
        }
    }

    /** Whether the key is one of Cloudflare's published Turnstile test keys. */
    public static function isTestKey(string $key): bool
    {
        return preg_match('/^[123]x0{10,}[A-F]{2}$/', trim($key)) === 1;
    }
}
