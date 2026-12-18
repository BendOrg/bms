<?php

use App\Providers\AppServiceProvider;
use Modules\Core\CoreServiceProvider;
use Modules\Groups\GroupsServiceProvider;
use Modules\Register\RegisterServiceProvider;
use Modules\WorkHours\WorkHoursServiceProvider;

return [
    AppServiceProvider::class,
    CoreServiceProvider::class,
    GroupsServiceProvider::class,
    RegisterServiceProvider::class,
    WorkHoursServiceProvider::class,
];
