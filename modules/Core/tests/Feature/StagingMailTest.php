<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Mail\MailHeldBack;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

/** Sends a plain mail through the real mailer (the array transport) and gives back how many it holds. */
function stagingMailSend(string $to, ?string $cc = null): int
{
    Mail::raw('Made-up text', function ($message) use ($to, $cc) {
        $message->to($to)->subject('Made-up');
        if ($cc !== null) {
            $message->cc($cc);
        }
    });

    return stagingMailHeld();
}

function stagingMailHeld(): int
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
}

function stagingMailScene(array $list): void
{
    app()->detectEnvironment(fn () => 'staging');
    config(['bms.staging_mail_to' => $list, 'bms.ops_email' => ['ops@example.test']]);
}

it('sends staging\'s mail only to the listed reviewers and the operations address', function () {
    stagingMailScene(['reviewer@example.test']);

    expect(stagingMailSend('Reviewer@Example.test'))->toBe(1)
        ->and(stagingMailSend('ops@example.test'))->toBe(2)
        ->and(fn () => stagingMailSend('resident@example.test'))->toThrow(MailHeldBack::class)
        // One address off the list holds the whole mail back.
        ->and(fn () => stagingMailSend('reviewer@example.test', 'resident@example.test'))->toThrow(MailHeldBack::class)
        ->and(stagingMailHeld())->toBe(2);
});

it('sends nobody mail from staging while no list is set', function () {
    stagingMailScene([]);

    expect(fn () => stagingMailSend('reviewer@example.test'))->toThrow(MailHeldBack::class)->and(stagingMailHeld())->toBe(0);
});

it('leaves mail alone anywhere but on staging', function (string $environment) {
    config(['bms.staging_mail_to' => ['reviewer@example.test']]);
    app()->detectEnvironment(fn () => $environment);

    expect(stagingMailSend('resident@example.test'))->toBe(1);
})->with(['production', 'local', 'testing']);

it('gives no password link to a resident who is not a listed reviewer, and says so in the trail', function () {
    stagingMailScene(['reviewer@example.test']);
    $resident = Contact::factory()->create(['email' => 'resident@example.test']);
    $reviewer = Contact::factory()->create(['email' => 'reviewer@example.test']);

    (new SendForgotLink($resident->id))->handle();
    (new SendForgotLink($reviewer->id))->handle();

    expect(stagingMailHeld())->toBe(1)
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe(['reviewer@example.test'])
        ->and(AuditEntry::query()->where('action', 'password_link_failed')->sole()->text())->toContain('MailHeldBack')
        ->and(AuditEntry::query()->where('action', 'password_forgot_sent')->count())->toBe(1);
});
