<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Mappers\VrfMapper;
use App\Services\Netbox\SyncFilters;

/**
 * VRF NetBox (ipam/vrfs) → réseaux Mercator (networks). Type opt-in
 * (NETBOX_SYNC_NETWORKS ou --type=networks).
 *
 * Les VRF ne sont rattachés à aucun site : --site ne les filtre pas, --tenant et
 * NETBOX_TAGS oui. Les noms de VRF ne sont pas uniques dans NetBox : homonymes suffixés
 * par le route distinguisher, puis par le tenant.
 */
class VrfSyncHandler implements DisambiguatesHomonymNames, SyncHandler
{
    public function __construct(private readonly VrfMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'ipam/vrfs';
    }

    public function mercatorEndpoint(): string
    {
        return 'networks';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return null;
    }

    public function netboxScopeParams(SyncFilters $filters): array
    {
        return array_filter(['tenant' => $filters->tenants, 'tag' => $filters->tags]);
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
        return [$item['rd'] ?? null, $item['tenant']['name'] ?? null];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
