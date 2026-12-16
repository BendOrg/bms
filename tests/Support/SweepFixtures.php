<?php

namespace Tests\Support;

use Modules\Core\Models\Contact;

/**
 * What a module gives the route sweep in tests/Feature/Architecture/ChangeRoutesSweepTest.php: one
 * made-up record for each parameter of its routes, and the form fields its forms need. The sweep
 * finds the class as Modules\<Name>\tests\Feature\SweepRecords and asks the modules in the order of
 * bootstrap/providers.php, so a module can reuse a record of a module it builds on instead of naming
 * the parameter again.
 */
interface SweepFixtures
{
    /**
     * @param  array<string, int|string|null>  $earlier  the records of the modules asked before this one
     * @return array<string, int|string|null> route parameter name => the value to put in the path
     */
    public function parameters(Contact $actor, array $earlier): array;

    /**
     * Fields sent with every request, so that a refusal is not hidden behind a validation error.
     *
     * @param  array<string, int|string|null>  $parameters  every module's records
     * @return array<string, string|int>
     */
    public function fields(array $parameters): array;
}
