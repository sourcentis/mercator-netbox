<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class SiteMapper
{
    use AppendsUnmappedFields;

    /**
     * Site NetBox (dcim/sites) → payload Mercator sites.
     *
     * Région, groupe, tenant, facility, adresses, fuseau horaire, coordonnées, statut
     * et ASN n'ont pas de champ Mercator dédié : ils sont sérialisés dans la
     * description (cf. AppendsUnmappedFields).
     */
    public function map(array $item, array $context): array
    {
        return [
            'name' => $item['name'],
            'description' => $this->buildDescription($item),
        ];
    }
}
