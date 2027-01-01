<?php

// The Work hours module's technical limits, read as config('workhours.<key>') (#148). Business rules (hours,
// rates, limits) are dated policy settings, never here.
return [
    // Lines one save of Record time may hold (#466): a line for every day of a month, in one short transaction.
    'lines_per_save' => 31,
];
