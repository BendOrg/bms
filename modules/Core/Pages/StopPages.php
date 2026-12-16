<?php

namespace Modules\Core\Pages;

use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Exceptions that stop a page with a plain message rather than an error: a missing policy setting, log-in
 * switched off, no work-hours period yet. A module names its own from its service provider; Core renders
 * them all one way (a 503 with the message under a heading), so bootstrap/app.php names no module's class.
 *
 *     $stops->add(NoPeriodBefore::class, 'There is no work-hours period yet');
 */
class StopPages
{
    /** @var array<class-string<Throwable>, array{heading: string, policyHint: bool}> */
    private array $stops = [];

    /**
     * @param  class-string<Throwable>  $exception  the class, and every class that extends it
     * @param  bool  $policyHint  whether to point officers to Policies, where a missing setting is entered
     */
    public function add(string $exception, string $heading, bool $policyHint = false): void
    {
        $this->stops[$exception] = ['heading' => $heading, 'policyHint' => $policyHint];
    }

    /** The page for an exception that stops with a message, or null for any other. */
    public function render(Throwable $e): ?Response
    {
        foreach ($this->stops as $class => $stop) {
            if ($e instanceof $class) {
                return response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), ...$stop], 503);
            }
        }

        return null;
    }
}
