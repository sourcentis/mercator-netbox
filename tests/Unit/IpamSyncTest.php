<?php

use App\Services\Netbox\Handlers\PrefixSyncHandler;
use App\Services\Netbox\Handlers\VlanSyncHandler;
use App\Services\Netbox\NetboxSyncService;
use App\Services\Netbox\SyncFilters;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

function nbVlan(int $id, string $name, int $vid, string $site): array
{
    return ['id' => $id, 'name' => $name, 'vid' => $vid, 'status' => ['value' => 'active'], 'site' => ['id' => $id, 'slug' => $site, 'name' => $site], 'group' => null];
}

it('distingue les VLAN homonymes par site', function () {
    $mercator = new FakeMercatorClient;
    $vlans = [nbVlan(1, 'Data', 100, 'dm-akron'), nbVlan(2, 'Data', 100, 'dm-albany'), nbVlan(3, 'Voice', 200, 'dm-akron')];

    app(NetboxSyncService::class)->sync(new FakeNetboxClient(['ipam/vlans' => $vlans]), $mercator, app(VlanSyncHandler::class));

    expect(array_keys($mercator->byName('vlans')))->toEqualCanonicalizing(['Data (dm-akron)', 'Data (dm-albany)', 'Voice'])
        ->and($mercator->byName('vlans')['Voice']['vlan_id'])->toBe(200);
});

it('crée les préfixes parents avant les enfants et rattache VLAN et parent, en un seul run', function (bool $dryRun) {
    $service = app(NetboxSyncService::class);
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient([
        'ipam/vlans' => netboxFixture('netbox_vlans'),
        'ipam/prefixes' => array_reverse(netboxFixture('netbox_prefixes')), // enfants d'abord
    ]);
    $logs = captureLogs();

    $service->sync($netbox, $mercator, app(VlanSyncHandler::class), $dryRun);
    $stats = $service->sync($netbox, $mercator, app(PrefixSyncHandler::class), $dryRun);

    expect($stats)->toMatchArray(['created' => 5, 'errors' => 0])
        ->and($logs->where('level', 'warning')->reject(fn ($log) => str_contains($log->message, 'sans Entité Mercator')))->toBeEmpty();

    if ($dryRun) {
        expect($logs->pluck('message')->implode("\n"))->toContain('CREATE 10.112.129.0/24 — payload: {"name":"10.112.129.0\/24","address":"10.112.129.0\/24","type":"Access - Data","vlan_id":-1,"subnetwork_id":-60');
    } else {
        $subnets = $mercator->byName('subnetworks');
        expect($subnets['10.112.0.0/15']['subnetwork_id'])->toBeNull()
            ->and($subnets['10.112.128.0/17']['subnetwork_id'])->toBe($subnets['10.112.0.0/15']['id'])
            ->and($subnets['10.112.128.0/22']['subnetwork_id'])->toBe($subnets['10.112.128.0/17']['id'])
            ->and($subnets['10.112.129.0/24']['subnetwork_id'])->toBe($subnets['10.112.128.0/22']['id'])
            ->and($subnets['10.112.129.0/24']['vlan_id'])->toBe($mercator->byName('vlans')['Data']['id']);
    }
})->with(['écriture' => false, 'dry-run' => true]);

it('distingue un même préfixe dans plusieurs VRF', function () {
    $mercator = new FakeMercatorClient;
    $prefix = fn ($id, $vrf) => ['id' => $id, 'prefix' => '10.0.0.0/24', 'status' => ['value' => 'active'], 'vrf' => $vrf ? ['id' => $vrf, 'name' => "VRF-{$vrf}"] : null];

    app(NetboxSyncService::class)->sync(new FakeNetboxClient(['ipam/prefixes' => [$prefix(1, null), $prefix(2, 7), $prefix(3, 8)]]), $mercator, app(PrefixSyncHandler::class));

    expect(array_keys($mercator->byName('subnetworks')))->toEqualCanonicalizing(['10.0.0.0/24 (Global)', '10.0.0.0/24 (VRF-7)', '10.0.0.0/24 (VRF-8)']);
});

it('rattache un préfixe filtré par site à son parent hors filtre déjà présent dans Mercator', function () {
    $prefixes = netboxFixture('netbox_prefixes');
    $mercator = new FakeMercatorClient(['subnetworks' => [['id' => 500, 'name' => '10.112.128.0/22', 'ext_refs' => '{NETBOX}60']]]);
    $netbox = new FakeNetboxClient(['ipam/prefixes' => fn ($params) => isset($params['site'])
        ? array_values(array_filter($prefixes, fn ($p) => ($p['scope']['slug'] ?? null) === 'dm-akron'))
        : $prefixes,
    ]);

    app(NetboxSyncService::class)->sync($netbox, $mercator, app(PrefixSyncHandler::class), filters: new SyncFilters(sites: ['dm-akron']));

    expect($mercator->byName('subnetworks')['10.112.129.0/24']['subnetwork_id'])->toBe(500)
        ->and($mercator->data['subnetworks'])->toHaveKey(500);
});
