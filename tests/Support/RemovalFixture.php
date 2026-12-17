<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\Removals;

/**
 * Made-up removal requests for the tests of Core's data removal and of the modules that keep data it
 * removes (#142). Core's own; it names no other module.
 */
final class RemovalFixture
{
    /** Accepts the application policy with the given keeping period for roll data, from 1 July 2016. */
    public static function keepYears(string $years = '7'): void
    {
        PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => $years], '2016-07-01');
    }

    public static function officer(): Contact
    {
        return Contact::factory()->inGroup('admin-team')->create();
    }

    /** A made-up person with every detail a removal wipes. */
    public static function person(string $email = 'zq@example.test'): Contact
    {
        return Contact::factory()->create([
            'first_name' => 'Zebedee', 'last_name' => 'Quux', 'email' => $email,
            'phone' => '02 5550 1234', 'mobile' => '0400 000 111',
            'address' => '1 Made-up Road', 'notes' => 'Prefers mornings',
        ]);
    }

    /** The person's own request, prepared by an officer. */
    public static function prepared(Contact $person): RemovalRequest
    {
        $removals = app(Removals::class);
        $request = $removals->ask($person, $person, 'on_page');
        $removals->prepare($request, self::officer());

        return $request;
    }

    /** Confirms the request, by the officer given or a new one, and returns who confirmed. */
    public static function confirm(RemovalRequest $request, ?Contact $by = null): Contact
    {
        $by ??= self::officer();
        test()->actingAs($by);
        app(Removals::class)->confirm($request, $by);

        return $by;
    }

    /** A confirmed request for the person, by two made-up officers. */
    public static function confirmed(Contact $person): RemovalRequest
    {
        $request = self::prepared($person);
        self::confirm($request);

        return $request->fresh();
    }

    /** Finance Team says the request's bills are settled. */
    public static function settled(RemovalRequest $request): void
    {
        $finance = Contact::factory()->inGroup('finance-team')->create();
        test()->actingAs($finance);
        app(Removals::class)->billsSettled($request, $finance, 'Paid in full');
    }

    /** A request saved straight in the state given, for the pages' tests. */
    public static function request(Contact $person, string $status = 'asked', ?Contact $preparer = null, ?Contact $askedBy = null): RemovalRequest
    {
        $request = new RemovalRequest;
        $request->forceFill([
            'contact_id' => $person->id, 'asked_at' => now(), 'asked_how' => 'on_page', 'asked_by' => ($askedBy ?? $person)->id,
            'status' => $status, 'prepared_by' => $preparer?->id, 'prepared_at' => $preparer ? now() : null,
        ])->save();

        return $request;
    }

    /** Sends the log to a file of its own for the test, and gives its path. */
    public static function logFile(): string
    {
        $path = storage_path('logs/made-up-'.Str::random(12).'.log');
        config(['logging.channels.made_up' => ['driver' => 'single', 'path' => $path, 'level' => 'debug'], 'logging.default' => 'made_up']);
        test()->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }
}
