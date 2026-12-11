<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /** What the faked Cloudflare Turnstile answers. A test sets it to see a refusal. */
    public array $turnstileAnswer = ['success' => true];

    /** What the faked Have I Been Pwned range lookup answers: no known suffixes unless a test sets some. */
    public string $pwnedAnswer = '';

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches the internet: Turnstile and the breached-password check answer from here.
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/*' => fn () => Http::response($this->turnstileAnswer),
            'api.pwnedpasswords.com/*' => fn () => Http::response($this->pwnedAnswer),
        ]);
    }
}
