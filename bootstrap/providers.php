<?php

use App\Providers\AppServiceProvider;
use App\Providers\ConfigurationApplicabilityServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\StudioPanelProvider;
use App\Providers\HcmProgrammeServiceProvider;
use App\Providers\ParityServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    StudioPanelProvider::class,
    ParityServiceProvider::class,
    ConfigurationApplicabilityServiceProvider::class,
    HcmProgrammeServiceProvider::class,
];
