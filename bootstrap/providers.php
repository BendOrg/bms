<?php

use App\Providers\AppServiceProvider;
use Modules\Core\CoreServiceProvider;
use Modules\Register\RegisterServiceProvider;

return [
    AppServiceProvider::class,
    CoreServiceProvider::class,
    RegisterServiceProvider::class,
];
