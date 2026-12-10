<?php

namespace App\Services\Netbox\Handlers\Devices;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\SupportsBayResolution;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\DeviceRoleRouter;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\DeviceMapper;

/**
 * Devices NetBox (dcim/devices) → un des neuf types d'équipements Mercator, selon le
 * rôle du device (cf. DeviceRoleRouter). Les neuf handlers lisent la même collection
 * NetBox avec les mêmes paramètres : NetboxClient ne la télécharge qu'une fois par run.
 *
 * Un device dont le rôle change de type est retiré de l'ancien endpoint (orphelin :
 * exclu par rôle, cf. règle A) et créé sur le nouveau.
 *
 * Les noms de devices ne sont uniques que par site et tenant : homonymes suffixés par
 * le slug du site, puis « site / tenant ».
 */
abstract class DeviceSyncHandler implements DisambiguatesHomonymNames, SupportsBayResolution, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(
        protected readonly DeviceMapper $mapper,
        protected readonly DeviceRoleRouter $router,
    ) {}

    /**
     * Type SyncPlan (clé de NETBOX_DEVICE_ROLES_*), ex. "physical_switches".
     */
    abstract public function deviceType(): string;

    public function netboxEndpoint(): string
    {
        return 'dcim/devices';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'devices';
    }

    public function processOrphans(): bool
    {
        return true;
    }

    public function filterItem(array $item): bool
    {
        return $this->router->routes($item, $this->deviceType());
    }

    public function homonymLabels(array $item): array
    {
        $site = $item['site']['slug'] ?? null;
        $tenant = $item['tenant']['slug'] ?? null;

        return [$site, $site !== null && $tenant !== null ? "{$site} / {$tenant}" : null];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context, $this->mercatorEndpoint());
    }
}
