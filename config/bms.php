<?php

return [
    // Technical limits. Business rules (hours, rates, limits) are dated policy settings, never here.
    'password_min_length' => 12,
    'login_max_attempts' => 5,
    'login_lockout_minutes' => 15,
    'password_link_days' => 7,
    'backup_keep_days' => 30,
    'backup_dir' => storage_path('backups'),
    'backup_timeout_seconds' => 1800,
    'backup_mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    // Shared password for the made-up log-ins. Set in .env; the seeder refuses when empty.
    'seed_password' => env('SEED_PASSWORD'),
];
