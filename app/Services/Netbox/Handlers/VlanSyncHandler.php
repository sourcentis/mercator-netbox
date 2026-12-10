<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\VlanMapper;

/**
 * VLAN NetBox (ipam/vlans) → VLAN Mercator.
 *
 * Les noms de VLAN se répètent d'un site à l'autre (le jeu de démonstration compte 19
 * VLAN « Data ») : homonymes suffixés par le slug du site (à défaut le groupe de VLAN),
 * puis par le groupe, puis par le numéro.
 */
class VlanSyncHandler implements DisambiguatesHomonymNames, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly VlanMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'ipam/vlans';
    }

    public function mercatorEndpoint(): string
    {
        return 'vlans';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'vlans';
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
        $group = $item['group']['name'] ?? null;

        return [
            $item['site']['slug'] ?? $group,
            $group,
            isset($item['vid']) ? "vid {$item['vid']}" : null,
        ];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
