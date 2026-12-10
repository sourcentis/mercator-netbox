<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\RestrictsNameFallback;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\RackMapper;

/**
 * Racks NetBox (dcim/racks) → baies Mercator.
 *
 * Les noms de racks ne sont uniques que par location (le jeu de démo NetBox compte 13
 * racks « Comms closet ») : homonymes suffixés par le slug du site, puis
 * "site / location".
 */
class RackSyncHandler implements DisambiguatesHomonymNames, RestrictsNameFallback, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly RackMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'dcim/racks';
    }

    public function mercatorEndpoint(): string
    {
        return 'bays';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'default';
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
        $site = $item['site']['slug'] ?? null;
        $location = $item['location']['name'] ?? null;

        return [$site, $site !== null && $location !== null ? "{$site} / {$location}" : null];
    }

    /**
     * Repli par nom limité aux baies Mercator du même site (ou sans site, si l'objet NetBox
     * n'en a pas lui-même de résolu).
     */
    public function acceptsNameFallback(array $mercatorItem, array $payload): bool
    {
        $mercatorSite = isset($mercatorItem['site_id']) ? (int) $mercatorItem['site_id'] : null;

        return $mercatorSite === ($payload['site_id'] ?? null);
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
