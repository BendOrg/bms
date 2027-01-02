<?php

return [
    // Technical limits. Business rules (hours, rates, limits) are dated policy settings, never here.
    'password_min_length' => 12,
    'login_max_attempts' => 5,
    // Log-in and password posts one address (an IPv6 /64 counts as one) may send a minute, whatever the email.
    'login_posts_per_minute' => 30,
    'login_lockout_minutes' => 15,
    // A log-in's session ends this long after it began, however busy (#154); config/session.php's lifetime is the idle limit.
    'session_absolute_hours' => 12,
    // Wrong passwords for one log-in from all addresses together before it pauses for login_lockout_minutes and its owner is mailed (#156).
    'login_account_max_attempts' => 20,
    // A browser that finished a log-in is known to it for this long: during that pause its right password still gets in (#320).
    'login_known_browser_days' => 90,
    // Wrong passwords from such known browsers, all together, before they too wait out the pause.
    'login_known_browser_max_attempts' => 5,
    // Failed log-ins from one address, across any accounts, within the window block that address (#78).
    'ip_block_failures' => 10,
    'ip_block_window_minutes' => 15,
    'ip_block_hours' => 24,
    // Addresses and ranges (203.0.113.0/24) that are never blocked, comma-separated in .env.
    'ip_whitelist' => array_values(array_filter(array_map('trim', explode(',', (string) env('BMS_IP_WHITELIST', ''))))),
    // Cloudflare Turnstile on the log-in and password pages. Both are required; .env.example has Cloudflare's test keys, which production refuses (#159).
    'turnstile_site_key' => env('TURNSTILE_SITE_KEY'),
    'turnstile_secret_key' => env('TURNSTILE_SECRET_KEY'),
    // A local copy only: true stops sending anyone to two-step set-up. Ignored unless APP_ENV is local (#380).
    'two_step_off' => (bool) env('BMS_TWO_STEP_OFF', false),
    // The share link of the Bend calendar shown on the Calendar page (Modules\Core\Pages\BendCalendar). Anyone who has it can open the calendar, so it is set in .env only.
    'calendar_url' => env('BMS_CALENDAR_URL'),
    'password_link_hours' => 24,
    // How long the link that confirms a new log-in email works (#155).
    'email_change_link_hours' => 24,
    // One log-in gets a forgot-password link at most once in forgot_link_minutes; one address may ask for at most forgot_max_per_ip_hour of them an hour.
    'forgot_link_minutes' => 15,
    'forgot_max_per_ip_hour' => 5,
    // Who is mailed when a nightly job fails, comma-separated in .env. With none set, the failure is only logged.
    'ops_email' => array_values(array_filter(array_map('trim', explode(',', (string) env('BMS_OPS_EMAIL', ''))))),
    // The only people staging mails, besides ops_email, comma-separated in .env (#430). With none set it mails nobody. Ignored elsewhere.
    'staging_mail_to' => array_values(array_filter(array_map('trim', explode(',', (string) env('BMS_STAGING_MAIL_TO', ''))))),
    // Failed queue jobs (a forgot mail that could not be sent, with its address) are pruned after this many hours.
    'failed_jobs_keep_hours' => 168,
    // Backups are kept this many days. A deploy's own backups (bms-predeploy-*) are also kept by count: only the
    // newest backup_keep_pre_deploy of them, however many deploys a day brings (#336).
    'backup_keep_days' => 30,
    'backup_keep_pre_deploy' => 5,
    // When the nightly check of the whole audit chain runs (Australia/Sydney; never 02:00 to 03:59), #168.
    'audit_check_at' => '01:50',
    // The Admin pages warn when no nightly backup has succeeded for this many hours: a night missed, with time to
    // spare (#236). A deploy's backup does not count (#336).
    'backup_warn_after_hours' => 36,
    // BACKUP_DIR only for the backup-and-restore check (scripts/test-backup-restore.sh); leave it unset on the servers.
    'backup_dir' => env('BACKUP_DIR', storage_path('backups')),
    // The uploaded files (policy PDFs, paper sheets, board photos) go into a tar next to each dump (#233).
    'backup_files_dir' => storage_path('app/private'),
    // Transient tables: their structure is dumped, their rows never are (sessions can hold two-step secrets,
    // password_reset_tokens live links). failed_jobs holds the payloads of failed mails, addresses included.
    'backup_structure_only_tables' => ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'],
    'backup_timeout_seconds' => 1800,
    'backup_mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    // Two-step log-in: recovery codes given out, minutes a new secret waits for its first code, and the
    // 30-second steps a code may be off by.
    'two_step_recovery_codes' => 10,
    'two_step_pending_minutes' => 5,
    'two_step_window' => 1,
    // Shared password for the made-up log-ins. Set in .env; the seeder refuses when empty.
    'seed_password' => env('SEED_PASSWORD'),
    // The system admin a local import trial runs as (ImportPreparationSeeder, scripts/import-old-bms.sh).
    'import_admin_email' => env('IMPORT_ADMIN_EMAIL'),
    'import_admin_first_name' => env('IMPORT_ADMIN_FIRST_NAME'),
    'import_admin_last_name' => env('IMPORT_ADMIN_LAST_NAME'),
    // Strict-Transport-Security is sent only in these APP_ENV values, which are served over HTTPS (#234).
    // A day to start with, so a certificate problem cannot lock browsers out for long; raise it to a
    // year (31536000) once HTTPS has run without trouble.
    'hsts_environments' => ['production', 'staging'],
    'hsts_max_age' => 86400,
    // Content security policy reports (#234): posts one address may send a minute, and the largest post read.
    'csp_reports_per_minute' => 10,
    'csp_report_max_bytes' => 16384,
];
