<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\RestrictsNameFallback;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\LocationMapper;

/**
 * Locations NetBox (dcim/locations, arborescentes) → bâtiments Mercator.
 *
 * Traitées par profondeur croissante (_depth, cf. NetboxSyncService) pour créer les
 * parents avant les enfants. Les noms de locations ne sont uniques que par site (et par
 * parent) : homonymes suffixés par le slug du site, puis "site / parent".
 */
class LocationSyncHandler implements DisambiguatesHomonymNames, RestrictsNameFallback, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly LocationMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'dcim/locations';
    }

    public function mercatorEndpoint(): string
    {
        return 'buildings';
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
        $parent = $item['parent']['name'] ?? null;

        return [$site, $site !== null && $parent !== null ? "{$site} / {$parent}" : null];
    }

    /**
     * Repli par nom limité aux bâtiments Mercator du même site (ou sans site, si l'objet NetBox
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
