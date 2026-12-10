<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les commutateurs (NETBOX_DEVICE_ROLES_SWITCHES).
 */
class PhysicalSwitchSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'physical_switches';
    }

    public function mercatorEndpoint(): string
    {
        return 'physical-switches';
    }
}
