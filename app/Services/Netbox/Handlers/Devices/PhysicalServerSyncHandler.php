<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les serveurs physiques (NETBOX_DEVICE_ROLES_PHYSICAL_SERVERS).
 */
class PhysicalServerSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'physical_servers';
    }

    public function mercatorEndpoint(): string
    {
        return 'physical-servers';
    }
}
