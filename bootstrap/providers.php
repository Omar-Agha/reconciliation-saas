<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\CustomerPanelProvider;
use App\Providers\Filament\PlatformPanelProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    CustomerPanelProvider::class,
    PlatformPanelProvider::class,
    HorizonServiceProvider::class,
];
