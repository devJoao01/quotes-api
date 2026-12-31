<?php

use App\Integrations\Asaas\Providers\AsaasServiceProvider;
use App\Integrations\Sinpres\Providers\SinpresServiceProvider;
use App\Integrations\Storage\Providers\StorageServiceProvider;
use App\Integrations\WhatsApp\Providers\WhatsAppServiceProvider;
use App\Modules\Auth\Providers\AuthServiceProvider;
use App\Modules\Clients\Providers\ClientsServiceProvider;
use App\Modules\Quotes\Providers\QuotesServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    AuthServiceProvider::class,
    ClientsServiceProvider::class,
    QuotesServiceProvider::class,
    WhatsAppServiceProvider::class,
    StorageServiceProvider::class,
    SinpresServiceProvider::class,
    AsaasServiceProvider::class,
];
