<?php

use Carbon\CarbonInterface;
use Modules\Core\Settings\PolicySettings;

if (! function_exists('setting')) {
    /**
     * The policy setting in force on a date (default today). Throws when none is.
     */
    function setting(string $key, CarbonInterface|string|null $on = null): string
    {
        return app(PolicySettings::class)->get($key, $on);
    }
}
