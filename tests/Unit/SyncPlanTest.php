<?php

use App\Commands\NetboxSyncCommand;
use App\Services\Netbox\SyncPlan;

// ── Ordre d'exécution et sélection des types (§8) ────────────────────────────

it('exécute la synchronisation complète dans l\'ordre imposé, sans les types opt-in', function () {
    $types = (new SyncPlan)->resolve([])['types'];

    expect($types)->toBe([
        'tenant_groups', 'tenants', 'owner_groups', 'owners',
        'sites', 'locations', 'racks',
        'vlans', 'subnetworks',
        'physical_switches', 'physical_routers', 'physical_security_devices', 'physical_servers',
        'storage_devices', 'wifi_terminals', 'peripherals', 'phones', 'workstations',
        'clusters', 'logical_servers',
        'vm_links', 'cluster_links', 'physical_links',
    ]);
});

it('inclut networks quand NETBOX_SYNC_NETWORKS est activé, avant vlans et subnetworks', function () {
    $types = (new SyncPlan)->resolve([], ['networks'])['types'];

    expect(array_slice($types, 7, 3))->toBe(['networks', 'vlans', 'subnetworks']);
});

it('exécute un type opt-in demandé explicitement', function () {
    expect((new SyncPlan)->resolve(['networks'])['types'])->toBe(['networks']);
});

it('remet les types demandés dans l\'ordre imposé', function () {
    expect((new SyncPlan)->resolve(['racks', 'sites', 'locations'])['types'])
        ->toBe(['sites', 'locations', 'racks']);
});

it('accepte --type répété ou séparé par des virgules, casse et espaces ignorés', function () {
    expect((new SyncPlan)->resolve(['racks, Sites', 'locations', 'sites'])['types'])
        ->toBe(['sites', 'locations', 'racks']);
});

it('signale les types inconnus sans les exécuter', function () {
    $plan = (new SyncPlan)->resolve(['sites', 'computers']);

    expect($plan['types'])->toBe(['sites'])
        ->and($plan['unknown'])->toBe(['computers']);
});

it('ajoute un lien dont les deux côtés sont synchronisés dans le run partiel', function (array $requested, array $expected) {
    expect((new SyncPlan)->resolve($requested)['types'])->toBe($expected);
})->with([
    'vm_links (VM + hôtes)' => [['logical_servers', 'physical_servers'], ['physical_servers', 'logical_servers', 'vm_links']],
    'vm_links (VM + clusters)' => [['logical_servers', 'clusters'], ['clusters', 'logical_servers', 'vm_links']],
    'cluster_links et vm_links' => [['clusters', 'physical_servers', 'logical_servers'], ['physical_servers', 'clusters', 'logical_servers', 'vm_links', 'cluster_links']],
    'physical_links (tous les devices)' => [SyncPlan::DEVICE_TYPES, [...SyncPlan::DEVICE_TYPES, 'physical_links']],
]);

it('n\'ajoute pas un lien dont un côté manque, et le signale', function () {
    $plan = (new SyncPlan)->resolve(['logical_servers', 'physical_switches']);

    expect($plan['types'])->toBe(['physical_switches', 'logical_servers'])
        ->and($plan['skipped_links'])->toBe(['vm_links', 'physical_links']);
});

it('ne signale pas les liens sans rapport avec les types demandés', function () {
    expect((new SyncPlan)->resolve(['sites'])['skipped_links'])->toBe([]);
});

it('exécute toujours un lien demandé explicitement', function () {
    expect((new SyncPlan)->resolve(['physical_links'])['types'])->toBe(['physical_links']);
});

it('a une implémentation pour chaque type de l\'ordre imposé', function () {
    $command = new ReflectionClass(NetboxSyncCommand::class);
    $implemented = array_merge(
        array_keys($command->getProperty('handlers')->getDefaultValue()),
        array_keys($command->getProperty('links')->getDefaultValue()),
        ['physical_links'],
    );

    expect(array_diff(SyncPlan::ORDER, $implemented))->toBe([])
        ->and(array_diff($implemented, SyncPlan::ORDER))->toBe([]);
});
