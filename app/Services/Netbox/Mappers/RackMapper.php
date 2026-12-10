<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Netbox\Mappers\Concerns\ResolvesLocation;

class RackMapper
{
    use AppendsUnmappedFields;
    use ResolvesLocation;

    /**
     * Rack NetBox (dcim/racks) → payload Mercator bays.
     *
     * - type        ← rôle du rack, à défaut son modèle (rack_type), à défaut son
     *                 format (form_factor) ; les deux autres restent dans la description ;
     * - site_id     ← site du rack ;
     * - building_id ← location du rack (dans le même site).
     */
    public function map(array $item, array $context): array
    {
        $siteId = $this->resolveSiteId($item['site'] ?? null, $context);
        $building = $this->resolveBuilding($item['location'] ?? null, $siteId, $context);
        [$type, $typeField] = $this->rackType($item);

        return [
            'name' => $item['name'],
            'type' => $type,
            'description' => $this->buildDescription($item, array_filter(['site', 'location', $typeField])),
            'site_id' => $siteId,
            'building_id' => $building['id'] ?? null,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string} libellé et champ NetBox d'origine
     */
    private function rackType(array $item): array
    {
        foreach (['role', 'rack_type', 'form_factor'] as $field) {
            $value = $item[$field] ?? null;
            $label = is_array($value) ? ($value['label'] ?? $value['model'] ?? $value['name'] ?? $value['display'] ?? null) : null;

            if (is_string($label) && trim($label) !== '') {
                return [trim($label), $field];
            }
        }

        return [null, null];
    }
}
