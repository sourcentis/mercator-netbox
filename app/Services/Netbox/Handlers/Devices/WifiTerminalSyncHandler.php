<?php

namespace App\Services\Netbox\Handlers\Devices;

/**
 * Devices NetBox routés vers les bornes wifi (NETBOX_DEVICE_ROLES_WIFI_TERMINALS).
 */
class WifiTerminalSyncHandler extends DeviceSyncHandler
{
    public function deviceType(): string
    {
        return 'wifi_terminals';
    }

    public function mercatorEndpoint(): string
    {
        return 'wifi-terminals';
    }
}
