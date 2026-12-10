<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les périphériques (NETBOX_DEVICE_ROLES_PERIPHERALS).
 */
class PeripheralSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'peripherals';
    }

    public function mercatorEndpoint(): string
    {
        return 'peripherals';
    }
}
