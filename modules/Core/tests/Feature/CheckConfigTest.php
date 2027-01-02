<?php

// bms:check-config runs on every deploy before the site comes back up, and fails on a .env that is
// unsafe for a server (#241).

beforeEach(function () {
    config([
        'app.env' => 'production',
        'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.url' => 'https://bms.bend.org.au',
        'session.secure' => true,
        'session.encrypt' => true,
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'mail.example.test',
        'logging.default' => 'stack',
        'logging.channels.stack.channels' => ['daily'],
        'logging.channels.daily.level' => 'error',
        'bms.turnstile_site_key' => 'a-real-site-key',
        'bms.turnstile_secret_key' => 'a-real-secret-key',
        'bms.ops_email' => ['ops@example.test'],
    ]);
});

it('passes a safe server configuration', function () {
    $this->artisan('bms:check-config')
        ->expectsOutputToContain('safe for a server')
        ->assertExitCode(0);
});

it('accepts staging as a server environment', function () {
    config(['app.env' => 'staging', 'app.url' => 'https://staging.bend.org.au']);

    $this->artisan('bms:check-config')->assertExitCode(0);
});

it('fails on each unsafe setting, naming it', function (array $settings, string $named) {
    config($settings);

    $this->artisan('bms:check-config')
        ->expectsOutputToContain($named)
        ->assertExitCode(1);
})->with([
    'debug on' => [['app.debug' => true], 'APP_DEBUG'],
    'local environment' => [['app.env' => 'local'], 'APP_ENV'],
    'no key' => [['app.key' => ''], 'APP_KEY'],
    'plain http' => [['app.url' => 'http://bms.bend.org.au'], 'APP_URL'],
    'insecure cookie' => [['session.secure' => false], 'SESSION_SECURE_COOKIE'],
    'cookie left unset' => [['session.secure' => null], 'SESSION_SECURE_COOKIE'],
    'unencrypted sessions' => [['session.encrypt' => false], 'SESSION_ENCRYPT'],
    'mailpit' => [['mail.mailers.smtp.host' => 'mailpit'], 'MAIL_HOST'],
    'no mail host' => [['mail.mailers.smtp.host' => ''], 'MAIL_HOST'],
    'mail to the log' => [['mail.default' => 'log'], 'MAIL_MAILER'],
    'single log file' => [['logging.channels.stack.channels' => ['single']], 'LOG_STACK'],
    'debug log level' => [['logging.channels.daily.level' => 'debug'], 'LOG_LEVEL'],
    'no turnstile secret' => [['bms.turnstile_secret_key' => ''], 'TURNSTILE_SECRET_KEY'],
]);

it('only warns on staging about the hardening settings, so a deploy does not keep staging down for them', function (array $settings, string $named) {
    config($settings + ['app.env' => 'staging', 'app.url' => 'https://staging.bend.org.au']);

    $this->artisan('bms:check-config')
        ->expectsOutputToContain($named)
        ->assertExitCode(0);
})->with([
    'insecure cookie' => [['session.secure' => false], 'SESSION_SECURE_COOKIE'],
    'unencrypted sessions' => [['session.encrypt' => false], 'SESSION_ENCRYPT'],
    'mailpit' => [['mail.mailers.smtp.host' => 'mailpit'], 'MAIL_HOST'],
    'single log file' => [['logging.channels.stack.channels' => ['single']], 'LOG_STACK'],
    'debug log level' => [['logging.channels.daily.level' => 'debug'], 'LOG_LEVEL'],
]);

it('still fails on staging for debug pages, a missing key or plain http', function (array $settings, string $named) {
    config($settings + ['app.env' => 'staging', 'app.url' => 'https://staging.bend.org.au']);

    $this->artisan('bms:check-config')
        ->expectsOutputToContain($named)
        ->assertExitCode(1);
})->with([
    'debug on' => [['app.debug' => true], 'APP_DEBUG'],
    'no key' => [['app.key' => ''], 'APP_KEY'],
    'plain http' => [['app.url' => 'http://staging.bend.org.au'], 'APP_URL'],
]);

it('lists every problem at once', function () {
    config(['app.debug' => true, 'session.encrypt' => false]);

    $this->artisan('bms:check-config')
        ->expectsOutputToContain('APP_DEBUG')
        ->expectsOutputToContain('SESSION_ENCRYPT')
        ->assertExitCode(1);
});

it('only warns when nobody is mailed about failed nightly jobs', function () {
    config(['bms.ops_email' => []]);

    $this->artisan('bms:check-config')
        ->expectsOutputToContain('BMS_OPS_EMAIL')
        ->assertExitCode(0);
});

it('warns that staging mails nobody while no reviewer is listed', function () {
    config(['app.env' => 'staging', 'app.url' => 'https://staging.bend.org.au', 'bms.staging_mail_to' => []]);
    $this->artisan('bms:check-config')->expectsOutputToContain('BMS_STAGING_MAIL_TO')->assertExitCode(0);

    config(['bms.staging_mail_to' => ['reviewer@example.test']]);
    $this->artisan('bms:check-config')->doesntExpectOutputToContain('BMS_STAGING_MAIL_TO')->assertExitCode(0);
});
