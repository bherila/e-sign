<?php

use App\Providers\AppServiceProvider;
use App\Providers\ContractsServiceProvider;
use App\Providers\DeliveryServiceProvider;
use App\Providers\EvidenceServiceProvider;
use App\Providers\HealthServiceProvider;
use App\Providers\IntegrationServiceProvider;
use App\Providers\PreparationServiceProvider;
use App\Providers\SigningServiceProvider;

return [
    AppServiceProvider::class,
    DeliveryServiceProvider::class,
    EvidenceServiceProvider::class,
    HealthServiceProvider::class,
    IntegrationServiceProvider::class,
    PreparationServiceProvider::class,
    SigningServiceProvider::class,
    // Last: it extends the envelope event sink the Delivery and Evidence providers compose.
    ContractsServiceProvider::class,
];
