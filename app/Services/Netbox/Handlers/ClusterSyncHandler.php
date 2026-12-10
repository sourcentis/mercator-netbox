<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\ClusterMapper;

/**
 * Clusters NetBox (virtualization/clusters) → clusters Mercator.
 *
 * Les noms de clusters ne sont uniques que par groupe et par portée : homonymes
 * suffixés par le groupe, puis par la portée (site, région…).
 */
class ClusterSyncHandler implements DisambiguatesHomonymNames, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly ClusterMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'virtualization/clusters';
    }

    public function mercatorEndpoint(): string
    {
        return 'clusters';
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
        return [$item['group']['name'] ?? null, $item['scope']['name'] ?? $item['scope']['display'] ?? null];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
