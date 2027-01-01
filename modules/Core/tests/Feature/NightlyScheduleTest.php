<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Console\NightlyWaiting;
use Modules\Core\Mail\NightlyJobFailed;
use Modules\Core\Models\Contact;

/** The scheduled jobs that run once a night, keyed by command name. */
function nsNightlyEvents()
{
    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $e) => $e->expression !== '* * * * *')
        ->keyBy(fn (Event $e) => preg_replace('/^.*artisan\'?\s+/', '', $e->command));
}

it('runs every nightly job outside the hours that daylight saving repeats or skips', function () {
    // In Australia/Sydney the clocks go from 02:00 to 03:00 in October and from 03:00 back to 02:00 in April.
    expect(config('app.timezone'))->toBe('Australia/Sydney');
    expect(nsNightlyEvents())->not->toBeEmpty();

    nsNightlyEvents()->each(function (Event $e, string $command) {
        [, $hour] = explode(' ', $e->expression);
        expect(ctype_digit($hour))->toBeTrue("{$command} must run at a fixed hour")
            ->and((int) $hour)->not->toBeIn([2, 3], "{$command} runs in the daylight-saving hours");
    });
});

it('never lets a nightly job overlap itself, and never holds its lock into the next night', function () {
    nsNightlyEvents()->each(function (Event $e, string $command) {
        expect($e->withoutOverlapping)->toBeTrue("{$command} has no withoutOverlapping()")
            ->and($e->expiresAt)->toBeLessThanOrEqual(120);
    });
});

it('runs the nightly jobs at their times', function () {
    expect(nsNightlyEvents()->map(fn (Event $e) => $e->expression)->all())->toMatchArray([
        'wh:mint-periods' => '15 0 * * *',
        'register:leavers' => '10 1 * * *',
        'register:remind-stays' => '20 1 * * *',
        'core:finish-removals' => '30 1 * * *',
        'queue:prune-failed --hours='.config('bms.failed_jobs_keep_hours') => '45 0 * * *',
        'bms:backup' => '30 4 * * *',
        'bms:audit-check --record-only' => '50 1 * * *',
    ]);
});

it('prunes failed queue jobs every night, so a failed forgot mail does not keep its address for long', function () {
    $event = nsNightlyEvents()->first(fn (Event $e) => str_contains($e->command, 'queue:prune-failed'));

    expect($event)->not->toBeNull()
        ->and($event->command)->toContain('--hours='.config('bms.failed_jobs_keep_hours'));
});

/** Runs the hooks the scheduler runs after a job ended with this exit code. */
function nsFinishNightly(Event $event, int $exitCode): void
{
    $event->exitCode = $exitCode;
    $event->callAfterCallbacks(app());
}

it('mails the operations address when any nightly job fails', function () {
    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test', 'second@example.test']]);

    nsNightlyEvents()->each(fn (Event $e) => nsFinishNightly($e, 1));

    $sent = Mail::sent(NightlyJobFailed::class);
    expect($sent)->toHaveCount(nsNightlyEvents()->count())
        ->and($sent->map(fn ($mail) => $mail->job)->sort()->values()->all())->toBe(nsNightlyEvents()->keys()->sort()->values()->all());
    Mail::assertSent(NightlyJobFailed::class, fn ($mail) => $mail->hasTo('ops@example.test') && $mail->hasTo('second@example.test'));
});

it('has no scheduled job without a failure mail but the minutely queue worker', function () {
    // The worker runs every minute and fails jobs into failed_jobs rather than exiting non-zero; a mail per
    // minute would bury the operations address. Every other scheduled job is nightly, and the test above
    // shows each nightly job mails on failure, so a new job added outside the nightly list fails here.
    $others = collect(app(Schedule::class)->events())
        ->reject(fn (Event $e) => $e->expression !== '* * * * *')
        ->map(fn (Event $e) => preg_replace('/^.*artisan\'?\s+/', '', $e->command))
        ->values()->all();

    expect($others)->toHaveCount(1)
        ->and($others[0])->toStartWith('queue:work ');
});

it('sends nothing when a nightly job succeeds', function () {
    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test']]);

    nsNightlyEvents()->each(fn (Event $e) => nsFinishNightly($e, 0));

    Mail::assertNothingSent();
});

it('names the job and points to the log, without the job output', function () {
    $mail = new NightlyJobFailed('bms:backup', 'production', '2027-04-04 04:30');

    $mail->assertHasSubject('BMS nightly job failed: bms:backup (production)');
    $mail->assertSeeInText('bms:backup');
    $mail->assertSeeInText('storage/logs/laravel.log');
});

it('logs an error instead when no operations address is set', function () {
    Mail::fake();
    Log::spy();
    config(['bms.ops_email' => []]);

    nsFinishNightly(nsNightlyEvents()->get('bms:backup'), 1);

    Mail::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'bms:backup') && str_contains($message, 'BMS_OPS_EMAIL'));
});

it('logs and carries on when the failure mail cannot be sent', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));
    Log::spy();
    config(['bms.ops_email' => ['ops@example.test']]);

    nsFinishNightly(nsNightlyEvents()->get('bms:backup'), 1);

    Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'bms:backup'));
});

it('shows a nightly job that waits for its first policy on the Admin pages, and mails nobody (#337)', function () {
    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test']]);
    StarterGroups::ensureAll();
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    NightlyWaiting::record('wh:mint-periods', 'Waiting for the first Work Contributions Policy to come into effect.');

    $this->get('/audit')->assertOk()->assertSee('wh:mint-periods')->assertSee('Waiting for the first Work Contributions Policy to come into effect.');
    $this->get('/me')->assertOk()->assertDontSee('Waiting for the first Work Contributions Policy');
    Mail::assertNothingSent();
});
