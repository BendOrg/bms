<?php

return [
    // Technical limits. Business rules (hours, rates, limits) are dated policy settings, never here.
    'password_min_length' => 12,
    'login_max_attempts' => 5,
    // Log-in and password posts one address (an IPv6 /64 counts as one) may send a minute, whatever the email.
    'login_posts_per_minute' => 30,
    'login_lockout_minutes' => 15,
    // Wrong passwords for one log-in from all addresses together before it pauses for login_lockout_minutes and its owner is mailed (#156).
    'login_account_max_attempts' => 20,
    // Failed log-ins from one address, across any accounts, within the window block that address (#78).
    'ip_block_failures' => 10,
    'ip_block_window_minutes' => 15,
    'ip_block_hours' => 24,
    // Addresses and ranges (203.0.113.0/24) that are never blocked, comma-separated in .env.
    'ip_whitelist' => array_values(array_filter(array_map('trim', explode(',', (string) env('BMS_IP_WHITELIST', ''))))),
    // Cloudflare Turnstile on the log-in and password pages. Both are required; .env.example has Cloudflare's test keys, which production refuses (#159).
    'turnstile_site_key' => env('TURNSTILE_SITE_KEY'),
    'turnstile_secret_key' => env('TURNSTILE_SECRET_KEY'),
    'password_link_hours' => 24,
    // How long the link that confirms a new log-in email works (#155).
    'email_change_link_hours' => 24,
    // One log-in gets a forgot-password link at most once in forgot_link_minutes; one address may ask for at most forgot_max_per_ip_hour of them an hour.
    'forgot_link_minutes' => 15,
    'forgot_max_per_ip_hour' => 5,
    // Email look-ups one owner may make in a day when adding a tenant, refusals included.
    'owner_lookups_per_day' => 10,
    'backup_keep_days' => 30,
    'backup_dir' => storage_path('backups'),
    'backup_timeout_seconds' => 1800,
    'backup_mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    // Shared password for the made-up log-ins. Set in .env; the seeder refuses when empty.
    'two_step_recovery_codes' => 10,
    'two_step_pending_minutes' => 5,
    'two_step_window' => 1,
    'seed_password' => env('SEED_PASSWORD'),
];
