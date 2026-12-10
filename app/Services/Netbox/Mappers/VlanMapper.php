<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class VlanMapper
{
    use AppendsUnmappedFields;

    /** Longueur minimale d'un nom de VLAN Mercator (validation min:3). */
    private const NAME_MIN_LENGTH = 3;

    /**
     * VLAN NetBox (ipam/vlans) → payload Mercator vlans.
     *
     * - name    ← nom ; un nom trop court pour Mercator (ex. « 10 ») est complété par
     *             le numéro : « 10 (vid 10) » ;
     * - vlan_id ← numéro 802.1Q (vid) ;
     * - type    ← rôle ;
     * - site, groupe, tenant, statut, QinQ… → description.
     *
     * Les sous-réseaux ne sont jamais envoyés ici (l'API Mercator réaffecterait tous les
     * sous-réseaux du VLAN) : le lien est porté par le vlan_id de chaque sous-réseau.
     */
    public function map(array $item, array $context): array
    {
        $name = trim((string) ($item['name'] ?? ''));
        $vid = $item['vid'] ?? null;

        if (mb_strlen($name) < self::NAME_MIN_LENGTH && $vid !== null) {
            $name = $name === '' ? "VLAN {$vid}" : "{$name} (vid {$vid})";
        }

        $role = trim((string) ($item['role']['name'] ?? ''));

        return [
            'name' => $name,
            'vlan_id' => is_numeric($vid) ? (int) $vid : null,
            'type' => $role === '' ? null : $role,
            'description' => $this->buildDescription($item, ['vid', 'role']),
        ];
    }
}
