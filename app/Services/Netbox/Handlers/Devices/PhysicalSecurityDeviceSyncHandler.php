<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les équipements de sécurité (NETBOX_DEVICE_ROLES_SECURITY_DEVICES).
 */
class PhysicalSecurityDeviceSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'physical_security_devices';
    }

    public function mercatorEndpoint(): string
    {
        return 'physical-security-devices';
    }
}
