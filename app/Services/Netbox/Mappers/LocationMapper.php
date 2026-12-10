<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Netbox\Mappers\Concerns\ResolvesLocation;

class LocationMapper
{
    use AppendsUnmappedFields;
    use ResolvesLocation;

    /**
     * Location NetBox (dcim/locations, arborescente) → payload Mercator buildings.
     *
     * - site_id     ← site de la location (tag {NETBOX}<site.id>, repli par nom) ;
     * - building_id ← location parente (tag {NETBOX}<parent.id>) : NetboxSyncService
     *   traite les locations par profondeur croissante (_depth) et indexe chaque
     *   bâtiment dès sa création, si bien qu'un parent créé dans le même run est résolu.
     *
     * site_id et building_id sont toujours envoyés (même null) : un déplacement dans
     * NetBox est reflété dans Mercator.
     */
    public function map(array $item, array $context): array
    {
        $siteId = $this->resolveSiteId($item['site'] ?? null, $context);
        $parent = $this->resolveBuilding($item['parent'] ?? null, $siteId, $context);

        return [
            'name' => $item['name'],
            'description' => $this->buildDescription($item, ['site', 'parent']),
            'site_id' => $siteId,
            'building_id' => $parent['id'] ?? null,
        ];
    }
}
