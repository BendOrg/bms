<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Modules\Core\Pages\BendCalendar;
use Modules\Core\Security\TurnstileNotConfigured;

/**
 * Checks that the configuration, as the server's .env and the config cache give it, is safe for a server
 * (#241). The deploy runs it after `optimize` and before `up`, so a forgotten line in .env (debug pages on,
 * APP_ENV=local, which would let the seeders through, unencrypted sessions) keeps the site in maintenance
 * mode with the reason in the deploy log, instead of going live unnoticed. Run it by hand after editing .env.
 *
 * On staging the hardening settings (secure and encrypted sessions, the mail host, the log) only warn, so a
 * staging .env made from an older template does not keep staging down; on production every problem fails.
 *
 * Whether the Turnstile keys will do is decided by TurnstileNotConfigured::check(), which the log-in pages
 * use too, so the two can never disagree.
 */
class CheckConfig extends Command
{
    protected $signature = 'bms:check-config';

    protected $description = 'Check that the .env settings are safe for a server (fails if not)';

    public function handle(): int
    {
        $problems = $this->problems();
        $hardening = $this->hardening();
        $warnings = $this->warnings();
        if (config('app.env') === 'staging') {
            $warnings = array_merge($hardening, $warnings);
        } else {
            $problems = array_values(array_unique(array_merge($problems, $hardening)));
        }

        foreach ($warnings as $warning) {
            $this->warn('Warning: '.$warning);
        }
        if ($problems !== []) {
            $this->error('The settings are not safe for a server. Fix .env, run `php artisan optimize`, and check again:');
            foreach ($problems as $problem) {
                $this->line('- '.$problem);
            }

            return self::FAILURE;
        }
        $this->info('The settings are safe for a server.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function problems(): array
    {
        $problems = [];
        $env = config('app.env');
        if (! in_array($env, ['production', 'staging'], true)) {
            $problems[] = 'APP_ENV is '.var_export($env, true).'; a server must say production or staging. Anything else lets the seeders run.';
        }
        if (config('app.debug') === true) {
            $problems[] = 'APP_DEBUG is true; error pages would show the settings and the code to anyone.';
        }
        $key = config('app.key');
        if (! is_string($key) || trim($key) === '') {
            $problems[] = 'APP_KEY is not set.';
        }
        $url = config('app.url');
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            $problems[] = 'APP_URL does not start with https://; links in mails would go out over plain HTTP.';
        }

        try {
            TurnstileNotConfigured::check();
        } catch (TurnstileNotConfigured $e) {
            $problems[] = $e->getMessage();
        }

        return array_values(array_unique($problems));
    }

    /**
     * Settings that harden a server: they fail on production and only warn on staging.
     *
     * @return list<string>
     */
    private function hardening(): array
    {
        $problems = [];
        if (config('session.secure') !== true) {
            $problems[] = 'SESSION_SECURE_COOKIE is not true; the log-in cookie could travel over plain HTTP.';
        }
        if (config('session.encrypt') !== true) {
            $problems[] = 'SESSION_ENCRYPT is not true; a new two-step secret and the recovery codes would sit readable in the sessions table and in backups.';
        }

        $mailer = config('mail.default');
        if ($mailer !== 'smtp') {
            $problems[] = 'MAIL_MAILER is '.var_export($mailer, true).'; a server sends its mail by smtp.';
        } else {
            $host = config('mail.mailers.smtp.host');
            if (! is_string($host) || trim($host) === '' || $host === 'mailpit') {
                $problems[] = 'MAIL_HOST is '.var_export($host, true).'; a server needs the host of its mailbox.';
            }
        }

        foreach ($this->logChannels() as $channel) {
            if ($channel === 'single') {
                $problems[] = 'LOG_STACK is single; that log file grows without limit and keeps removed people. Use daily.';
            }
            if (config("logging.channels.{$channel}.level") === 'debug') {
                $problems[] = "LOG_LEVEL is debug (log channel {$channel}); a server logs at error.";
            }
        }

        return array_values(array_unique($problems));
    }

    /** @return list<string> */
    private function warnings(): array
    {
        $warnings = [];
        if (config('bms.ops_email') === []) {
            $warnings[] = 'BMS_OPS_EMAIL is empty, so a failed nightly job is only logged and nobody is mailed.';
        }
        if (config('app.env') === 'staging' && config('bms.staging_mail_to') === []) {
            $warnings[] = 'BMS_STAGING_MAIL_TO is empty, so staging mails nobody (besides BMS_OPS_EMAIL); "Forgot your password?" sends no link.';
        }

        if (BendCalendar::url() === null) {
            $warnings[] = 'BMS_CALENDAR_URL is not set to an https:// address, so the menu has no Calendar page.';
        }

        return $warnings;
    }

    /** @return list<string> */
    private function logChannels(): array
    {
        $default = (string) config('logging.default');
        if (config("logging.channels.{$default}.driver") === 'stack' || $default === 'stack') {
            return array_values(array_map('strval', (array) config("logging.channels.{$default}.channels")));
        }

        return [$default];
    }
}
