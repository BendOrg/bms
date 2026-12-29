<?php

// The Groups module's technical limits, read as config('groups.<key>') (#148). Business rules are dated
// policy settings, never here.
return [
    // Requests to join a group one person may send in an hour: each one mails the group's convenors (#440).
    'join_requests_per_hour' => 20,
];
