<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les routeurs (NETBOX_DEVICE_ROLES_ROUTERS).
 */
class PhysicalRouterSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'physical_routers';
    }

    public function mercatorEndpoint(): string
    {
        return 'physical-routers';
    }
}
