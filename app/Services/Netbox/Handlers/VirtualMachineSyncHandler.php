<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\VirtualMachineMapper;

/**
 * Machines virtuelles NetBox (virtualization/virtual-machines) → serveurs logiques
 * Mercator (logical-servers).
 *
 * Les noms de VM ne sont uniques que par cluster (et tenant) : homonymes suffixés par
 * le cluster (à défaut le site), puis « cluster / tenant ».
 */
class VirtualMachineSyncHandler implements DisambiguatesHomonymNames, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly VirtualMachineMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'virtualization/virtual-machines';
    }

    public function mercatorEndpoint(): string
    {
        return 'logical-servers';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'vms';
    }

    public function processOrphans(): bool
    {
        return true;
    }

    public function filterItem(array $item): bool
    {
        return true;
    }

    public function homonymLabels(array $item): array
    {
        $scope = $item['cluster']['name'] ?? $item['site']['slug'] ?? null;
        $tenant = $item['tenant']['slug'] ?? null;

        return [$scope, $scope !== null && $tenant !== null ? "{$scope} / {$tenant}" : null];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
