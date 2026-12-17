<?php

namespace Tests;

use Faker\Generator;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Modules\Core\Http\Middleware\EndOldSessions;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;

abstract class TestCase extends BaseTestCase
{
    /** What the faked Cloudflare Turnstile answers. A test sets it to see a refusal. */
    public array $turnstileAnswer = ['success' => true];

    /** What the faked Have I Been Pwned range lookup answers: no known suffixes unless a test sets some. */
    public string $pwnedAnswer = '';

    protected function setUp(): void
    {
        parent::setUp();

        // The same made-up data on every run of a test, so a test that fails on an unlucky
        // name or number fails every time and can be fixed (#247). Faker draws from PHP's
        // mt_rand, which this seeds for the factories and fake() alike.
        $this->app->make(Generator::class)->seed(crc32(static::class.'::'.$this->name()));

        // Most tests are about something else, so they skip the two-step set-up redirect. A test about it calls enforceTwoStep().
        $this->withoutMiddleware(RequireTwoStep::class);

        // No test reaches the internet: Turnstile and the breached-password check answer from here.
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/*' => fn () => Http::response($this->turnstileAnswer),
            'api.pwnedpasswords.com/*' => fn () => Http::response($this->pwnedAnswer),
        ]);
    }

    /**
     * As Laravel's, but a just-made user is read back first, as a real request reads the log-in from the
     * database: a factory's model lacks the columns it did not set, and with strict models (#151) reading
     * one of them (withdrawn_at, say) would throw where a real request never does.
     */
    public function be(Authenticatable $user, $guard = null)
    {
        if ($user instanceof Model && $user->exists && $user->wasRecentlyCreated) {
            $user->refresh();
        }

        // Acting as someone is a fresh log-in: the session's absolute age (#154) counts from now, as after a real one.
        $this->withSession([EndOldSessions::STARTED => now()->getTimestamp()]);

        return parent::be($user, $guard);
    }

    /** Puts the two-step set-up redirect back for this test. */
    protected function enforceTwoStep(): void
    {
        $this->app->offsetUnset(RequireTwoStep::class);
    }

    /**
     * Acts as the contact in a session that has passed the second step for their current two-step log-in,
     * as a real log-in with the code would leave it. A contact without one is simply acted as.
     */
    protected function actingAsVerified(Contact $contact): static
    {
        $this->actingAs($contact);
        $login = TwoStepLogin::currentFor($contact);
        if ($login !== null) {
            $this->withSession([RequireTwoStep::VERIFIED => $login->getKey()]);
        }

        return $this;
    }
}
