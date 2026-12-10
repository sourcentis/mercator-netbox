<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class ClusterMapper
{
    use AppendsUnmappedFields;

    /**
     * Cluster NetBox (virtualization/clusters) → payload Mercator clusters.
     *
     * - type ← type de cluster (ex. « VMware vSphere », « Google Cloud ») ;
     * - groupe, statut, tenant, portée (site, région…), ressources allouées → description.
     *
     * Les serveurs physiques membres et les serveurs logiques ne sont pas envoyés ici :
     * ce sont des liens, posés par ClusterLinkSyncService et VmLinkSyncService.
     */
    public function map(array $item, array $context): array
    {
        $type = trim((string) ($item['type']['name'] ?? ''));

        return [
            'name' => $item['name'],
            'type' => $type === '' ? null : $type,
            'description' => $this->buildDescription($item, ['type', 'scope_type', 'scope_id']),
        ];
    }
}
