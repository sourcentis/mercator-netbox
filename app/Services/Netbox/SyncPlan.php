<?php

namespace App\Services\Netbox;

/**
 * Ordre d'exécution des types de netbox:sync et règles de sélection.
 *
 * - L'ordre est imposé, quel que soit l'ordre des --type : chaque type résout ses
 *   références (site_id, building_id, bay_id, owner_id, vlan_id…) sur des objets
 *   Mercator synchronisés par les types précédents.
 * - Types opt-in (networks) : exécutés seulement s'ils sont demandés par --type ou
 *   activés par NETBOX_SYNC_<TYPE>=true.
 * - Liens (vm_links, cluster_links, physical_links) : dans un run partiel, un lien
 *   n'est ajouté que si les types dont il dépend sont synchronisés dans ce même run ;
 *   un lien demandé explicitement par --type est toujours exécuté.
 */
class SyncPlan
{
    public const DEVICE_TYPES = [
        'physical_switches',
        'physical_routers',
        'physical_security_devices',
        'physical_servers',
        'storage_devices',
        'wifi_terminals',
        'peripherals',
        'phones',
        'workstations',
    ];

    public const ORDER = [
        // Entités d'abord : owner_id / responsible_id de tous les types suivants.
        'tenant_groups',
        'tenants',
        'owner_groups',
        'owners',
        'sites',
        'locations',
        'racks',
        'networks',
        'vlans',
        'subnetworks',
        ...self::DEVICE_TYPES,
        'clusters',
        'logical_servers',
        'vm_links',
        'cluster_links',
        'physical_links',
    ];

    /** Types exclus de la synchronisation complète sauf activation (config netbox.sync.<type>). */
    public const OPT_IN = ['networks'];

    /**
     * Dépendances des liens pour un ajout implicite dans un run partiel :
     * 'all' = tous requis, 'any' = au moins un requis.
     *
     * @var array<string, array{all: list<string>, any: list<string>}>
     */
    public const LINK_DEPENDENCIES = [
        'vm_links' => ['all' => ['logical_servers'], 'any' => ['physical_servers', 'clusters']],
        'cluster_links' => ['all' => ['clusters', 'physical_servers'], 'any' => []],
        // Un câble relie deux devices de types quelconques : tous les types de devices
        // doivent avoir été synchronisés pour que le nettoyage des liens soit fiable.
        'physical_links' => ['all' => self::DEVICE_TYPES, 'any' => []],
    ];

    /**
     * @param  list<string>  $requested  valeurs de --type (vide = synchronisation complète)
     * @param  list<string>  $enabledOptIns  types opt-in activés par la configuration
     * @return array{types: list<string>, unknown: list<string>, skipped_links: list<string>}
     */
    public function resolve(array $requested, array $enabledOptIns = []): array
    {
        $requested = array_values(array_unique(array_map(
            fn ($t) => strtolower(trim((string) $t)),
            // --type=sites,racks est accepté au même titre que --type=sites --type=racks
            array_merge(...array_map(fn ($t) => explode(',', (string) $t), $requested ?: []))
        )));
        $requested = array_values(array_filter($requested, fn ($t) => $t !== ''));

        $unknown = array_values(array_diff($requested, self::ORDER));

        if ($requested === []) {
            $selected = array_values(array_filter(
                self::ORDER,
                fn ($t) => ! in_array($t, self::OPT_IN, true) || in_array($t, $enabledOptIns, true)
            ));

            return ['types' => $selected, 'unknown' => [], 'skipped_links' => []];
        }

        $selected = array_intersect(self::ORDER, $requested);
        $skippedLinks = [];

        foreach (self::LINK_DEPENDENCIES as $link => $deps) {
            if (in_array($link, $requested, true)) {
                continue;
            }

            $hasAll = array_diff($deps['all'], $selected) === [];
            $hasAny = $deps['any'] === [] || array_intersect($deps['any'], $selected) !== [];

            if ($hasAll && $hasAny) {
                $selected[] = $link;
            } elseif (array_intersect([...$deps['all'], ...$deps['any']], $selected) !== []) {
                $skippedLinks[] = $link;
            }
        }

        return [
            'types' => array_values(array_intersect(self::ORDER, $selected)),
            'unknown' => $unknown,
            'skipped_links' => $skippedLinks,
        ];
    }
}
