<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Netbox\Mappers\Concerns\WarnsUnresolvedReferences;
use Illuminate\Support\Facades\Log;

class PrefixMapper
{
    use AppendsUnmappedFields;
    use WarnsUnresolvedReferences;

    /**
     * Préfixe NetBox (ipam/prefixes) → payload Mercator subnetworks.
     *
     * - name          ← le préfixe lui-même (un préfixe NetBox n'a pas de nom) ;
     * - address       ← préfixe (CIDR) ;
     * - type          ← rôle ;
     * - vlan_id       ← VLAN du préfixe (VLAN Mercator tagué {NETBOX}<id>) ;
     * - subnetwork_id ← préfixe parent (plus long préfixe englobant du même VRF, cf.
     *                   PrefixTree), créé avant lui (traitement par profondeur) ;
     * - VRF, portée, tenant, statut, is_pool… → description (le VRF deviendra network_id
     *   avec le type networks).
     * Passerelle, zone, DMZ et wifi n'existent pas dans NetBox : non envoyés, ils restent
     * saisissables dans Mercator.
     */
    public function map(array $item, array $context): array
    {
        $role = trim((string) ($item['role']['name'] ?? ''));

        return [
            'name' => $item['prefix'],
            'address' => $item['prefix'],
            'type' => $role === '' ? null : $role,
            'vlan_id' => $this->resolveVlan($item['vlan'] ?? null, $context),
            'subnetwork_id' => $this->resolveParent((string) $item['id'], $context),
            'description' => $this->buildDescription($item, ['prefix', 'role', 'vlan', 'family', 'children', 'scope_type', 'scope_id']),
        ];
    }

    private function resolveVlan(?array $vlan, array $context): ?int
    {
        if (! isset($vlan['id'])) {
            return null;
        }

        $id = $context['refs']['vlans']['by_tag'][(string) $vlan['id']] ?? null;

        if ($id === null) {
            $this->warnUnresolved('VLAN', $vlan, 'vlans', $context);
        }

        return $id;
    }

    private function resolveParent(string $netboxId, array $context): ?int
    {
        $parent = $context['parents'][$netboxId] ?? null;

        if ($parent === null) {
            return null;
        }

        $id = $context['refs']['subnetworks']['by_tag'][$parent] ?? null;

        if ($id === null) {
            Log::debug("[subnetworks] Préfixe parent NetBox #{$parent} du préfixe #{$netboxId} absent de Mercator — subnetwork_id laissé vide");
        }

        return $id;
    }
}
