<?php

use App\Services\Netbox\DeviceRoleRouter;
use App\Services\Netbox\Handlers\Devices\PeripheralSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalRouterSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalServerSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalSwitchSyncHandler;
use App\Services\Netbox\NetboxSyncService;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

beforeEach(function () {
    config(['netbox.device_roles' => [
        'physical_switches' => ['access-switch', 'core-switch'],
        'physical_routers' => ['router'],
        'physical_servers' => ['server'],
        'peripherals' => ['patch-panel', 'pdu'],
    ]]);
});

function syncDevices(FakeNetboxClient $netbox, FakeMercatorClient $mercator, array $handlers, bool $dryRun = false): array
{
    $service = app(NetboxSyncService::class);
    $stats = [];
    foreach ($handlers as $handler) {
        $h = app($handler);
        $stats[$h->mercatorEndpoint()] = $service->sync($netbox, $mercator, $h, $dryRun);
    }

    return $stats;
}

function nbDevice(int $id, string $name, string $role, array $extra = []): array
{
    return $extra + [
        'id' => $id, 'name' => $name, 'display' => $name,
        'status' => ['value' => 'active'],
        'role' => ['id' => 1, 'slug' => $role, 'name' => ucfirst($role)],
        'site' => ['id' => 1, 'name' => 'Paris', 'slug' => 'paris'],
        'device_type' => ['model' => 'M1', 'manufacturer' => ['name' => 'Acme']],
    ];
}

it('répartit les devices réels de NetBox entre les endpoints selon leur rôle', function () {
    $mercator = new FakeMercatorClient;

    $stats = syncDevices(new FakeNetboxClient(['dcim/devices' => netboxFixture('netbox_devices')]), $mercator, [
        PhysicalSwitchSyncHandler::class, PhysicalRouterSyncHandler::class, PeripheralSyncHandler::class,
    ]);

    expect(array_keys($mercator->byName('physical-switches')))->toBe(['ncsu-coreswitch1'])
        ->and(array_keys($mercator->byName('physical-routers')))->toBe(['dmi01-akron-rtr01'])
        ->and(array_keys($mercator->byName('peripherals')))->toEqualCanonicalizing([
            'PP:MDF (ncsu-128)', 'PP:MDF (ncsu-117)', 'PP:MDF (ncsu-118)', 'Panduit 48-Port Patch Panel (74)',
        ])
        ->and(collect($stats)->sum('errors'))->toBe(0);
});

it('déplace un device dont le rôle change de type', function () {
    $mercator = new FakeMercatorClient(['physical-servers' => [['id' => 5, 'name' => 'srv1', 'ext_refs' => '{NETBOX}7']]]);
    $netbox = new FakeNetboxClient(['dcim/devices' => [nbDevice(7, 'srv1', 'access-switch')]]);

    $stats = syncDevices($netbox, $mercator, [PhysicalSwitchSyncHandler::class, PhysicalServerSyncHandler::class]);

    expect($stats['physical-switches']['created'])->toBe(1)
        ->and($stats['physical-servers']['deleted'])->toBe(1)
        ->and($mercator->byName('physical-switches')['srv1']['ext_refs'])->toBe('{NETBOX}7')
        ->and($mercator->data['physical-servers'])->toBe([]);
});

it('ne touche pas aux objets d\'un endpoint quand les devices sont non routés', function () {
    $mercator = new FakeMercatorClient(['physical-switches' => [['id' => 5, 'name' => 'tor1', 'ext_refs' => '{GLPI}3']]]);

    syncDevices(new FakeNetboxClient(['dcim/devices' => [nbDevice(7, 'tor1', 'tor-switch')]]), $mercator, [PhysicalSwitchSyncHandler::class]);

    expect($mercator->data['physical-switches'][5])->toMatchArray(['name' => 'tor1', 'ext_refs' => '{GLPI}3']);
});

it('réconcilie un device déjà inventorié par GLPI (même nom) en conservant sa référence', function () {
    $mercator = new FakeMercatorClient(['physical-servers' => [['id' => 5, 'name' => 'SRV-DB01', 'ext_refs' => '{GLPI}42']]]);

    syncDevices(new FakeNetboxClient(['dcim/devices' => [nbDevice(7, 'srv-db01', 'server', ['serial' => 'ABC'])]]), $mercator, [PhysicalServerSyncHandler::class]);

    expect($mercator->data['physical-servers'][5])->toMatchArray(['name' => 'srv-db01', 'serial_number' => 'ABC', 'ext_refs' => '{GLPI}42|{NETBOX}7']);
});

it('distingue des homonymes d\'un même site par leur tenant', function () {
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient(['dcim/devices' => [
        nbDevice(1, 'sw1', 'access-switch', ['tenant' => ['id' => 1, 'slug' => 'acme']]),
        nbDevice(2, 'sw1', 'access-switch', ['tenant' => ['id' => 2, 'slug' => 'globex']]),
    ]]);

    syncDevices($netbox, $mercator, [PhysicalSwitchSyncHandler::class]);

    expect(array_keys($mercator->byName('physical-switches')))->toEqualCanonicalizing(['sw1 (paris / acme)', 'sw1 (paris / globex)']);
});

it('ne calcule les homonymes que parmi les devices du même endpoint', function () {
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient(['dcim/devices' => [
        nbDevice(1, 'node1', 'access-switch'),
        nbDevice(2, 'node1', 'server', ['site' => ['id' => 2, 'slug' => 'lyon']]),
    ]]);

    syncDevices($netbox, $mercator, [PhysicalSwitchSyncHandler::class, PhysicalServerSyncHandler::class]);

    expect(array_keys($mercator->byName('physical-switches')))->toBe(['node1'])
        ->and(array_keys($mercator->byName('physical-servers')))->toBe(['node1']);
});

it('ne relit pas sites, bâtiments et baies Mercator pour chaque type de device', function () {
    $mercator = Mockery::spy(new FakeMercatorClient);

    syncDevices(new FakeNetboxClient(['dcim/devices' => []]), $mercator, [
        PhysicalSwitchSyncHandler::class, PhysicalRouterSyncHandler::class, PhysicalServerSyncHandler::class, PeripheralSyncHandler::class,
    ]);

    foreach (['sites', 'buildings', 'bays'] as $endpoint) {
        $mercator->shouldHaveReceived('getAll')->with($endpoint)->once();
    }
});

it('compte les devices sans routage dans le routeur partagé', function () {
    $logs = captureLogs();

    syncDevices(new FakeNetboxClient(['dcim/devices' => netboxFixture('netbox_devices')]), new FakeMercatorClient, [
        PhysicalSwitchSyncHandler::class, PeripheralSyncHandler::class,
    ]);
    app(DeviceRoleRouter::class)->reportUnrouted();

    expect($logs->pluck('message')->implode("\n"))->toContain('[devices] 2 device(s) sans routage, ignoré(s) — rôles : application-server (1), tor-switch (1)');
});
