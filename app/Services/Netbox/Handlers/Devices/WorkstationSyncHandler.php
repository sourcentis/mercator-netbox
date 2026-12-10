<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les postes de travail (NETBOX_DEVICE_ROLES_WORKSTATIONS).
 */
class WorkstationSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'workstations';
    }

    public function mercatorEndpoint(): string
    {
        return 'workstations';
    }
}
