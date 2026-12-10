<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les équipements de stockage (NETBOX_DEVICE_ROLES_STORAGE_DEVICES).
 */
class StorageDeviceSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'storage_devices';
    }

    public function mercatorEndpoint(): string
    {
        return 'storage-devices';
    }
}
