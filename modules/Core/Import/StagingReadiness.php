<?php

namespace Modules\Core\Import;

use Modules\Core\Mail\StagingMail;
use Modules\Core\Security\TurnstileNotConfigured;
use Modules\Core\Seeders\CoreSeeder;
use RuntimeException;

/** What staging's .env must hold before the real roll goes on it for a review (#430, docs/operations.md). */
final class StagingReadiness
{
    /** The safeguards. They must hold for every import, a check included. */
    public static function safeguards(ImportReport $report): void
    {
        if (StagingMail::reviewers() === []) {
            $report->problem('BMS_STAGING_MAIL_TO is empty in .env. List the reviewers\' email addresses there: staging mails nobody else, so nobody else can get a password.');
        }
        foreach (['turnstile_site_key' => 'TURNSTILE_SITE_KEY', 'turnstile_secret_key' => 'TURNSTILE_SECRET_KEY'] as $config => $name) {
            $value = trim((string) config("bms.{$config}"));
            if ($value === '' || TurnstileNotConfigured::isTestKey($value)) {
                $report->problem("{$name} in .env is empty or one of Cloudflare's test keys, which let every robot through. Put in the site's own key.");
            }
        }
    }

    /** What ImportPreparationSeeder needs. Asked before the database is wiped, not after. */
    public static function preparation(ImportReport $report): void
    {
        foreach (['import_admin_email', 'import_admin_first_name', 'import_admin_last_name'] as $config) {
            if (trim((string) config("bms.{$config}")) === '') {
                $report->problem(strtoupper($config).' is empty in .env. It names the system admin who runs the import.');
            }
        }
        try {
            CoreSeeder::seedPassword();
        } catch (RuntimeException $e) {
            $report->problem($e->getMessage());
        }
    }
}
