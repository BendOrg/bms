<?php

// The Register module's technical limits, read as config('register.<key>') (#148). Business rules (hours,
// rates, limits) are dated policy settings, never here. env() is allowed in this file: it is cached with the rest.
return [
    // Email look-ups one owner may make in a day when adding a tenant, refusals included.
    'owner_lookups_per_day' => 10,
    // How many days back the nightly reminder looks for stays past their expected end: enough for a few missed nights.
    'stay_reminder_days_back' => 14,
];
