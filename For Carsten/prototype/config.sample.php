<?php
// Copy to config.php and fill in. Never commit config.php.
return [
    'db_dsn'  => 'mysql:host=localhost;dbname=bend_bms_proto;charset=utf8mb4',
    'db_user' => 'bms_proto',
    'db_pass' => 'change-me',
    'prototype' => true,   // true = role switcher in the header, no passwords. Never true on a live site.
    // Log-in safety (technical, not policy): failed tries before a pause, pause length, shortest password, link lifetime.
    'login_max_tries' => 5,
    'login_lock_minutes' => 15,
    'password_min_length' => 12,
    'setpw_link_days' => 7,
    'backup_keep_days' => 30,   // tools/backup.php removes older backups
    'base_url' => 'https://bms.example.org/',   // used to build the one-time password links
    'app_name'  => 'Bend BMS (prototype)',
    'street_name' => 'Example Lane',
    'timezone' => 'Australia/Sydney',   // all dates and times (audit trail, sign-offs) in Bend's local time   // the street every house number is on
];
