<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Mappers\SiteMapper;
use App\Services\Netbox\SyncFilters;

/**
 * Sites NetBox (dcim/sites) → sites Mercator. Les noms de sites sont uniques dans
 * NetBox : pas de désambiguïsation.
 */
class SiteSyncHandler implements SyncHandler
{
    public function __construct(private readonly SiteMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'dcim/sites';
    }

    public function mercatorEndpoint(): string
    {
        return 'sites';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'default';
    }

    /**
     * --site filtre les sites eux-mêmes par leur slug.
     */
    public function netboxScopeParams(SyncFilters $filters): array
    {
        return array_filter([
            'slug' => $filters->sites,
            'tenant' => $filters->tenants,
            'tag' => $filters->tags,
        ]);
    }

    public function processOrphans(): bool
    {
        return true;
    }

    public function filterItem(array $item): bool
    {
        return true;
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
