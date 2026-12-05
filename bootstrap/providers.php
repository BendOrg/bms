<?php

use App\Providers\AppServiceProvider;
use Modules\Core\CoreServiceProvider;
use Modules\Register\RegisterServiceProvider;
use Modules\WorkHours\WorkHoursServiceProvider;

return [
    AppServiceProvider::class,
    CoreServiceProvider::class,
    RegisterServiceProvider::class,
    WorkHoursServiceProvider::class,
];
