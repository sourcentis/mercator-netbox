<?php

namespace App\Providers;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Mercator\MercatorClient;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\DeviceRoleRouter;
use App\Services\Netbox\NetboxClient;
use App\Services\Netbox\SyncPlan;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Clients HTTP
        $this->app->singleton(NetboxClientInterface::class, fn () => new NetboxClient(config('netbox.netbox'))
        );

        $this->app->singleton(MercatorClientInterface::class, fn () => new MercatorClient(config('netbox.mercator'))
        );

        $this->app->alias(NetboxClientInterface::class, NetboxClient::class);
        $this->app->alias(MercatorClientInterface::class, MercatorClient::class);

        $this->app->singleton(SyncPlan::class);

        // Une instance par run : partagée par les neuf handlers de devices et la
        // commande (devices sans routage comptés une seule fois).
        $this->app->singleton(DeviceRoleRouter::class, fn () => DeviceRoleRouter::fromConfig());
    }
}
