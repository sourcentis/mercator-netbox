<?php

use App\Services\Netbox\Handlers\SiteSyncHandler;
use App\Services\Netbox\Links\PhysicalLinkSyncService;
use App\Services\Netbox\NetboxSyncService;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

function ownedSite(int $id, string $name, ?array $tenant, ?array $owner, bool $withOwnerField = true): array
{
    $site = ['id' => $id, 'name' => $name, 'slug' => strtolower($name), 'status' => ['value' => 'active'], 'tenant' => $tenant];

    return $withOwnerField ? $site + ['owner' => $owner] : $site;
}

function ownershipEntities(): array
{
    return [
        ['id' => 1, 'name' => 'Initech', 'ext_refs' => '{NETBOX-TENANT}1|{NETBOX-OWNER}4'],
        ['id' => 2, 'name' => 'Équipe réseau', 'ext_refs' => '{NETBOX-OWNER}1'],
    ];
}

it('renseigne owner_id et responsible_id depuis le tenant et l\'owner NetBox', function () {
    $mercator = new FakeMercatorClient(['entities' => ownershipEntities()]);
    $netbox = new FakeNetboxClient(['dcim/sites' => [
        ownedSite(1, 'Paris', ['id' => 1, 'name' => 'Initech'], ['id' => 1, 'name' => 'Équipe réseau']),
        ownedSite(2, 'Lyon', null, null),
        ownedSite(3, 'Nice', ['id' => 1, 'name' => 'Initech'], null, withOwnerField: false),
    ]]);

    app(NetboxSyncService::class)->sync($netbox, $mercator, app(SiteSyncHandler::class));

    $sites = $mercator->byName('sites');
    expect($sites['Paris'])->toMatchArray(['owner_id' => 1, 'responsible_id' => 2])
        ->and($sites['Paris']['description'])->toBe('"status" : "active"')
        ->and($sites['Lyon'])->toMatchArray(['owner_id' => null, 'responsible_id' => null])
        ->and($sites['Nice'])->toHaveKey('owner_id', 1)->not->toHaveKey('responsible_id');
});

it('laisse inchangés les champs dont l\'Entité est absente, avec un seul warning', function () {
    $mercator = new FakeMercatorClient(['sites' => [['id' => 9, 'name' => 'Paris', 'owner_id' => 33, 'responsible_id' => null, 'ext_refs' => '{NETBOX}1']]]);
    $logs = captureLogs();
    $tenant = ['id' => 8, 'name' => 'Pied Piper'];

    app(NetboxSyncService::class)->sync(new FakeNetboxClient(['dcim/sites' => [ownedSite(1, 'Paris', $tenant, null), ownedSite(2, 'Lyon', $tenant, null)]]), $mercator, app(SiteSyncHandler::class));

    expect($mercator->data['sites'][9]['owner_id'])->toBe(33)
        ->and($logs->where('level', 'warning')->pluck('message')->all())
        ->toBe(["[sites] tenant NetBox « Pied Piper » (#8) sans Entité Mercator — owner_id laissé inchangé (synchronisez d'abord le type tenants)"]);
});

it('reporte tenant et owner en description sur un Mercator sans owner_id', function () {
    $mercator = new FakeMercatorClient([
        'entities' => ownershipEntities(),
        'sites' => [['id' => 9, 'name' => 'Lyon', 'ext_refs' => '{NETBOX}2', 'description' => null]],
    ]);
    $logs = captureLogs();

    app(NetboxSyncService::class)->sync(new FakeNetboxClient(['dcim/sites' => [
        ownedSite(1, 'Paris', ['id' => 1, 'name' => 'Initech'], ['id' => 1, 'name' => 'Équipe réseau']),
        ownedSite(2, 'Lyon', null, null),
    ]]), $mercator, app(SiteSyncHandler::class));

    $paris = $mercator->byName('sites')['Paris'];
    expect($paris)->not->toHaveKey('owner_id')
        ->and($paris['description'])->toBe('"status" : "active"<br>"tenant" : "Initech"<br>"owner" : "Équipe réseau"')
        ->and($logs->where('level', 'warning')->pluck('message')->all())
        ->toBe(['[sites] Mercator ne gère pas owner_id / responsible_id sur sites : tenant et owner reportés dans la description']);
});

it('renseigne le propriétaire et le responsable des liens physiques', function () {
    $mercator = new FakeMercatorClient([
        'entities' => ownershipEntities(),
        'physical-switches' => [['id' => 10, 'name' => 'sw', 'ext_refs' => '{NETBOX}1']],
        'physical-servers' => [['id' => 20, 'name' => 'srv', 'ext_refs' => '{NETBOX}14']],
    ]);
    $end = fn ($device, $port) => ['object_type' => 'dcim.interface', 'object' => ['name' => $port, 'device' => ['id' => $device]]];
    $cable = ['id' => 5, 'status' => ['value' => 'connected'], 'tenant' => ['id' => 1, 'name' => 'Initech'], 'owner' => ['id' => 1, 'name' => 'Équipe réseau'],
        'a_terminations' => [$end(1, 'Gi1')], 'b_terminations' => [$end(14, 'eth0')]];

    app(PhysicalLinkSyncService::class)->sync(new FakeNetboxClient(['dcim/cables' => [$cable]]), $mercator);

    expect(array_values($mercator->data['physical-links'])[0])->toMatchArray(['owner_id' => 1, 'responsible_id' => 2, 'description' => '"status" : "connected"']);
});
