<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les téléphones (NETBOX_DEVICE_ROLES_PHONES).
 */
class PhoneSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'phones';
    }

    public function mercatorEndpoint(): string
    {
        return 'phones';
    }
}
