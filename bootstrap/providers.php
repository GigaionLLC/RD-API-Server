<?php

use App\Providers\AppServiceProvider;
use App\Providers\HashingServiceProvider;
use App\Providers\LoggingServiceProvider;

return [
    AppServiceProvider::class,
    HashingServiceProvider::class,
    LoggingServiceProvider::class,
];
