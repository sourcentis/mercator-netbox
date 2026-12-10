<?php

namespace App\Services\Netbox\Handlers;

use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\PreparesContext;
use App\Services\Netbox\Contracts\SupportsNetworkResolution;
use App\Services\Netbox\Contracts\SupportsVlanResolution;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Handlers\Concerns\AppliesSiteScope;
use App\Services\Netbox\Mappers\PrefixMapper;
use App\Services\Netbox\PrefixTree;

/**
 * Préfixes NetBox (ipam/prefixes) → sous-réseaux Mercator (subnetworks).
 *
 * Nommés par leur préfixe ; un même préfixe peut exister dans plusieurs VRF : homonymes
 * suffixés par le VRF (« Global » hors VRF), puis par le site. Traités par profondeur
 * croissante (_depth) pour créer les parents avant les enfants.
 */
class PrefixSyncHandler implements DisambiguatesHomonymNames, PreparesContext, SupportsNetworkResolution, SupportsVlanResolution, SyncHandler
{
    use AppliesSiteScope;

    public function __construct(private readonly PrefixMapper $mapper) {}

    public function netboxEndpoint(): string
    {
        return 'ipam/prefixes';
    }

    public function mercatorEndpoint(): string
    {
        return 'subnetworks';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return 'prefixes';
    }

    public function processOrphans(): bool
    {
        return true;
    }

    public function filterItem(array $item): bool
    {
        return true;
    }

    /**
     * Même préfixe dans plusieurs VRF (ou en double dans un VRF) : VRF, puis site.
     */
    public function homonymLabels(array $item): array
    {
        return [$item['vrf']['name'] ?? 'Global', $item['scope']['slug'] ?? $item['scope']['name'] ?? null];
    }

    public function prepareContext(array $population): array
    {
        return ['parents' => PrefixTree::parents($population)];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context);
    }
}
