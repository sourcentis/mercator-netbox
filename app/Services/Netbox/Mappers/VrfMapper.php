<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class VrfMapper
{
    use AppendsUnmappedFields;

    /**
     * VRF NetBox (ipam/vrfs) → payload Mercator networks.
     *
     * - name ← nom ;
     * - type ← « VRF » ;
     * - route distinguisher, route targets, enforce_unique, tags, custom fields → description.
     *
     * La liste subnetworks n'est jamais envoyée (l'API Mercator réaffecterait tous les
     * sous-réseaux) : le lien est porté par le network_id de chaque sous-réseau. Les
     * besoins de sécurité (DICT) et le protocole restent saisis dans Mercator.
     */
    public function map(array $item, array $context): array
    {
        return [
            'name' => $item['name'],
            'type' => 'VRF',
            'description' => $this->buildDescription($item),
        ];
    }
}
