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
     * - network_id    ← VRF (réseau Mercator tagué {NETBOX}<id>, type opt-in networks).
     *                   Réseaux non gérés par le connecteur (aucun réseau tagué, type
     *                   networks désactivé) : network_id n'est jamais envoyé et le VRF
     *                   est reporté dans la description ;
     * - portée, statut, is_pool… → description.
     * Passerelle, zone, DMZ et wifi n'existent pas dans NetBox : non envoyés, ils restent
     * saisissables dans Mercator.
     */
    public function map(array $item, array $context): array
    {
        $role = trim((string) ($item['role']['name'] ?? ''));
        [$network, $networkResolved] = $this->resolveNetwork($item['vrf'] ?? null, $context);

        $payload = [
            'name' => $item['prefix'],
            'address' => $item['prefix'],
            'type' => $role === '' ? null : $role,
            'vlan_id' => $this->resolveVlan($item['vlan'] ?? null, $context),
            'subnetwork_id' => $this->resolveParent((string) $item['id'], $context),
        ];

        if ($networkResolved) {
            $payload['network_id'] = $network;
        }

        $mapped = ['prefix', 'role', 'vlan', 'family', 'children', 'scope_type', 'scope_id'];

        return $payload + ['description' => $this->buildDescription($item, $networkResolved ? [...$mapped, 'vrf'] : $mapped)];
    }

    /**
     * @return array{0: ?int, 1: bool} network_id et « à envoyer »
     */
    private function resolveNetwork(?array $vrf, array $context): array
    {
        $networks = $context['refs']['networks']['by_tag'] ?? [];
        $managed = $networks !== [] || (bool) config('netbox.sync.networks', false);

        if (! $managed) {
            return [null, false];
        }

        if (! isset($vrf['id'])) {
            return [null, true];
        }

        $id = $networks[(string) $vrf['id']] ?? null;

        if ($id === null) {
            $this->warnUnresolved('VRF', $vrf, 'networks', $context);

            return [null, false];
        }

        return [$id, true];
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
