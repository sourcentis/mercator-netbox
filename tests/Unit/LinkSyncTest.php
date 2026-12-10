<?php

use App\Services\Netbox\DeviceRoleRouter;
use App\Services\Netbox\Links\ClusterLinkSyncService;
use App\Services\Netbox\Links\VmLinkSyncService;
use App\Services\Netbox\SyncFilters;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

/**
 * Mercator : 2 serveurs physiques NetBox (10, 11) + 1 serveur GLPI (12),
 * 2 clusters NetBox (20, 21) + 1 cluster manuel (22), 2 serveurs logiques NetBox.
 */
function virtualizationMercator(): FakeMercatorClient
{
    return new FakeMercatorClient([
        'physical-servers' => [
            ['id' => 10, 'name' => 'esx1', 'ext_refs' => '{NETBOX}1'],
            ['id' => 11, 'name' => 'esx2', 'ext_refs' => '{GLPI}5|{NETBOX}2'],
            ['id' => 12, 'name' => 'srv-glpi', 'ext_refs' => '{GLPI}9'],
        ],
        'clusters' => [
            ['id' => 20, 'name' => 'vSphere-A', 'ext_refs' => '{NETBOX}100'],
            ['id' => 21, 'name' => 'vSphere-B', 'ext_refs' => '{NETBOX}101'],
            ['id' => 22, 'name' => 'Cluster manuel', 'ext_refs' => null],
        ],
        'logical-servers' => [
            ['id' => 30, 'name' => 'vm1', 'ext_refs' => '{NETBOX}500'],
            ['id' => 31, 'name' => 'vm2', 'ext_refs' => '{NETBOX}501'],
            ['id' => 32, 'name' => 'vm-manuelle', 'ext_refs' => null],
        ],
    ]);
}

function nbVm(int $id, ?int $deviceId, ?int $clusterId): array
{
    return [
        'id' => $id, 'name' => "vm{$id}", 'status' => ['value' => 'active'],
        'device' => $deviceId ? ['id' => $deviceId, 'name' => "dev{$deviceId}"] : null,
        'cluster' => $clusterId ? ['id' => $clusterId, 'name' => "cl{$clusterId}"] : null,
    ];
}

function vmLinks(FakeNetboxClient $netbox, FakeMercatorClient $mercator, bool $dryRun = false): array
{
    return app(VmLinkSyncService::class)->sync($netbox, $mercator, $dryRun);
}

// ── vm_links ─────────────────────────────────────────────────────────────────

it('lie une VM à son hôte et à son cluster', function () {
    $mercator = virtualizationMercator();

    $stats = vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 1, 100), nbVm(501, null, 101)]]), $mercator);

    expect($stats)->toMatchArray(['updated' => 2, 'unchanged' => 0, 'errors' => 0])
        ->and($mercator->relations['logical-servers'][30])->toBe(['physical_servers' => [10], 'clusters' => [20]])
        ->and($mercator->relations['logical-servers'][31])->toBe(['clusters' => [21]]) // relation inchangée non envoyée
        ->and($mercator->data['logical-servers'][30]['name'])->toBe('vm1');
});

it('ne réécrit pas des liens déjà à jour', function () {
    $mercator = virtualizationMercator();
    $mercator->relations['logical-servers'][30] = ['physical_servers' => [10], 'clusters' => [20]];

    $stats = vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 1, 100)]]), $mercator);

    expect($stats)->toMatchArray(['updated' => 0, 'unchanged' => 1])->and($mercator->writes)->toBe([]);
});

it('remplace les liens NetBox obsolètes et conserve les liens des autres sources', function () {
    $mercator = virtualizationMercator();
    // vm1 : migrée de esx2 vers esx1 dans NetBox ; liée aussi à srv-glpi et au cluster manuel.
    $mercator->relations['logical-servers'][30] = ['physical_servers' => [11, 12], 'clusters' => [21, 22]];

    vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 1, 100)]]), $mercator);

    expect($mercator->relations['logical-servers'][30])->toBe(['physical_servers' => [10, 12], 'clusters' => [20, 22]]);
});

it('retire les liens NetBox d\'une VM sans hôte ni cluster, en gardant les autres', function () {
    $mercator = virtualizationMercator();
    $mercator->relations['logical-servers'][30] = ['physical_servers' => [10, 12], 'clusters' => [20]];

    vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, null, null)]]), $mercator);

    expect($mercator->relations['logical-servers'][30])->toBe(['physical_servers' => [12], 'clusters' => []]);
});

it('ignore un hôte ou un cluster absent de Mercator, et les VM sans serveur logique', function () {
    $mercator = virtualizationMercator();

    $stats = vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 99, 999), nbVm(777, 1, 100)]]), $mercator);

    expect($stats)->toMatchArray(['updated' => 0, 'unchanged' => 1, 'skipped' => 1])
        ->and($mercator->writes)->toBe([]);
});

it('ne touche ni aux serveurs logiques non tagués ni aux VM hors des filtres', function () {
    $mercator = virtualizationMercator();
    $netbox = new FakeNetboxClient(['virtualization/virtual-machines' => fn ($params) => ($params['site'] ?? null) === ['paris'] ? [nbVm(500, 1, 100)] : []]);

    app(VmLinkSyncService::class)->sync($netbox, $mercator, filters: new SyncFilters(sites: ['paris']));

    expect(array_keys($mercator->relations['logical-servers']))->toBe([30])
        ->and($netbox->calls[0])->toBe(['virtualization/virtual-machines', ['site' => ['paris']]]);
});

it('n\'écrit rien en dry-run mais compte les liens à mettre à jour', function () {
    $mercator = virtualizationMercator();

    $stats = vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 1, 100)]]), $mercator, dryRun: true);

    expect($stats['updated'])->toBe(1)->and($mercator->writes)->toBe([]);
});

it('compte une erreur Mercator sur un serveur logique et continue', function () {
    $logs = captureLogs();
    $mercator = virtualizationMercator();
    $mercator->rejectNames = ['vm1'];

    $stats = vmLinks(new FakeNetboxClient(['virtualization/virtual-machines' => [nbVm(500, 1, 100), nbVm(501, 2, 101)]]), $mercator);

    expect($stats)->toMatchArray(['updated' => 1, 'errors' => 1])
        ->and($logs->firstWhere('level', 'error')->message)->toStartWith('[vm-links] Erreur sur vm1 :');
});

// ── cluster_links ────────────────────────────────────────────────────────────

it('lie un serveur physique NetBox au cluster de son device, en gardant les autres clusters', function () {
    config(['netbox.device_roles.physical_servers' => ['server']]);
    app()->forgetInstance(DeviceRoleRouter::class);
    $mercator = virtualizationMercator();
    $mercator->relations['physical-servers'][10] = ['clusters' => [21, 22]];
    $device = fn ($id, $cluster) => ['id' => $id, 'name' => "esx{$id}", 'role' => ['slug' => 'server'], 'cluster' => $cluster ? ['id' => $cluster, 'name' => "cl{$cluster}"] : null];

    $stats = app(ClusterLinkSyncService::class)->sync(new FakeNetboxClient(['dcim/devices' => [$device(1, 100), $device(2, null), $device(3, 100)]]), $mercator);

    expect($stats)->toMatchArray(['updated' => 1, 'unchanged' => 1, 'errors' => 0])
        ->and($mercator->relations['physical-servers'][10])->toBe(['clusters' => [20, 22]])
        ->and($mercator->relations['physical-servers'])->not->toHaveKey(12);
});
