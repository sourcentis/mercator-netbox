<?php

$parseList = fn (?string $s): array => array_values(
    array_filter(array_map('trim', explode(',', $s ?? '')), fn ($v) => $v !== '')
);

// Listes de rôles de device : comparées sans tenir compte de la casse (slug ou nom).
$parseRoles = fn (?string $s): array => array_map('mb_strtolower', $parseList($s));

$bool = fn (string $key, bool $default) => filter_var(env($key, $default), FILTER_VALIDATE_BOOL);

return [

    'netbox' => [
        'url' => env('NETBOX_URL'),
        // Jeton API lecture seule. Jeton v2 (NetBox ≥ 4.5) : "nbt_<clé>.<secret>",
        // envoyé en "Authorization: Bearer" ; jeton v1 (legacy) : "Authorization: Token".
        'token' => env('NETBOX_TOKEN'),
        // Vide = détection automatique (préfixe nbt_ ⇒ bearer, sinon token)
        'token_type' => env('NETBOX_TOKEN_TYPE') ?: null,
        'verify_ssl' => $bool('NETBOX_VERIFY_SSL', true),
        'timeout' => (int) env('NETBOX_TIMEOUT', 30),
        // Taille de page demandée (bornée côté serveur par MAX_PAGE_SIZE NetBox, défaut 1000)
        'page_size' => (int) env('NETBOX_PAGE_SIZE', 1000),
        // Nouvelles tentatives sur 429 / 5xx / erreur réseau (backoff exponentiel borné)
        'retries' => (int) env('NETBOX_RETRIES', 3),
    ],

    'mercator' => [
        'url' => env('MERCATOR_URL'),
        'login' => env('MERCATOR_LOGIN'),
        'password' => env('MERCATOR_PASSWORD'),
        // Périmètre Mercator de la synchronisation : seuls ses objets sont réconciliés,
        // mis à jour et nettoyés, et les objets créés y sont rangés. Vide = aucun
        // perimeter_id envoyé. Surchargé par l'option --perimeter.
        'perimeter_id' => filled(env('MERCATOR_PERIMETER_ID')) ? (int) env('MERCATOR_PERIMETER_ID') : null,
    ],

    'sync' => [
        'dry_run' => $bool('SYNC_DRY_RUN', false),
        // Types opt-in, ajoutés à la synchronisation complète quand activés
        'networks' => $bool('NETBOX_SYNC_NETWORKS', false),
        // Câbles d'alimentation (powerport / poweroutlet / powerfeed) ; les câbles
        // réseau sont toujours synchronisés
        'power_cables' => $bool('NETBOX_SYNC_POWER_CABLES', false),
        // Objets Mercator dont la source NetBox a disparu : delete (défaut, comme
        // mercator-glpi : suppression si tagué {NETBOX}, [OLD] sinon), old (toujours
        // [OLD], jamais de suppression) ou keep (aucun nettoyage)
        'orphans' => strtolower((string) env('NETBOX_ORPHANS', 'delete')),
    ],

    // ── Filtrage ─────────────────────────────────────────────────────────────
    // Filtres de périmètre (sites, tenants, tags) : un objet exclu n'est jamais
    // supprimé de Mercator. Filtres de statut : un objet exclu est traité comme
    // orphelin (cf. README « Filtrage »).

    'filters' => [
        'sites' => $parseList(env('NETBOX_SITES')),
        'tenants' => $parseList(env('NETBOX_TENANTS')),
        'tags' => $parseList(env('NETBOX_TAGS')),
    ],

    // Statuts NetBox acceptés (valeurs : active, planned, staged, offline…) ;
    // vide = tous. Les surcharges par famille remplacent la valeur par défaut.
    // Filtrés côté connecteur, pas par la requête NetBox : NetBox répond 400 à un
    // statut inconnu du modèle, or les choix diffèrent (« retired » existe pour un
    // site, pas pour un rack ; « offline » pour un device, pas pour un site).
    'allowed_statuses' => [
        'default' => $parseList(env('NETBOX_ALLOWED_STATUSES')),
        'devices' => $parseList(env('NETBOX_ALLOWED_STATUSES_DEVICES')),
        'vms' => $parseList(env('NETBOX_ALLOWED_STATUSES_VMS')),
        'prefixes' => $parseList(env('NETBOX_ALLOWED_STATUSES_PREFIXES')),
        'vlans' => $parseList(env('NETBOX_ALLOWED_STATUSES_VLANS')),
        // Câbles (connected, planned, decommissioning) : pas d'héritage de
        // NETBOX_ALLOWED_STATUSES, dont les valeurs (active…) n'existent pas pour un
        // câble et excluraient — donc supprimeraient — tous les liens physiques.
        'cables' => $parseList(env('NETBOX_ALLOWED_STATUSES_CABLES')),
    ],

    // ── Routage des devices par rôle (slug ou nom, insensible à la casse) ─────
    // Un rôle ne peut être routé que vers un seul type. Les devices dont le rôle
    // n'est routé nulle part sont ignorés (et comptés dans les logs).

    'device_roles' => [
        'physical_switches' => $parseRoles(env('NETBOX_DEVICE_ROLES_SWITCHES', 'access-switch,core-switch,distribution-switch,switch')),
        'physical_routers' => $parseRoles(env('NETBOX_DEVICE_ROLES_ROUTERS', 'router,core-router')),
        'physical_security_devices' => $parseRoles(env('NETBOX_DEVICE_ROLES_SECURITY_DEVICES', 'firewall')),
        'physical_servers' => $parseRoles(env('NETBOX_DEVICE_ROLES_PHYSICAL_SERVERS', 'server')),
        'storage_devices' => $parseRoles(env('NETBOX_DEVICE_ROLES_STORAGE_DEVICES', 'storage')),
        'wifi_terminals' => $parseRoles(env('NETBOX_DEVICE_ROLES_WIFI_TERMINALS', 'access-point,wireless-ap')),
        'peripherals' => $parseRoles(env('NETBOX_DEVICE_ROLES_PERIPHERALS', 'pdu,console-server,patch-panel')),
        'phones' => $parseRoles(env('NETBOX_DEVICE_ROLES_PHONES', 'phone')),
        'workstations' => $parseRoles(env('NETBOX_DEVICE_ROLES_WORKSTATIONS', '')),
    ],

];
