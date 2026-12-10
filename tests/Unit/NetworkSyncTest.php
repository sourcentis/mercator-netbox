<?php

use App\Services\Netbox\Handlers\PrefixSyncHandler;
use App\Services\Netbox\Handlers\VrfSyncHandler;
use App\Services\Netbox\Mappers\PrefixMapper;
use App\Services\Netbox\Mappers\VrfMapper;
use App\Services\Netbox\NetboxSyncService;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

it('mappe un VRF NetBox réel : RD et route targets en description', function () {
    $payload = (new VrfMapper)->map(netboxFixture('netbox_vrfs')[0], []);

    expect($payload)->toBe([
        'name' => 'Alpha',
        'type' => 'VRF',
        'description' => '"rd" : "65000:100"<br>"import_targets" : "65000:2, 65000:101"<br>"export_targets" : "65000:1, 65000:102"',
    ]);
});

it('distingue les VRF homonymes par route distinguisher', function () {
    $mercator = new FakeMercatorClient;
    $vrf = fn ($id, $rd) => ['id' => $id, 'name' => 'Clients', 'rd' => $rd, 'tenant' => null];

    app(NetboxSyncService::class)->sync(new FakeNetboxClient(['ipam/vrfs' => [$vrf(1, '65000:1'), $vrf(2, '65000:2')]]), $mercator, app(VrfSyncHandler::class));

    expect(array_keys($mercator->byName('networks')))->toEqualCanonicalizing(['Clients (65000:1)', 'Clients (65000:2)']);
});

function prefixWithVrf(?array $vrf): array
{
    return ['id' => 8, 'prefix' => '10.0.0.0/24', 'status' => ['value' => 'active'], 'vrf' => $vrf];
}

it('n\'envoie pas network_id tant que les réseaux ne sont pas gérés, et garde le VRF en description', function () {
    $payload = (new PrefixMapper)->map(prefixWithVrf(['id' => 1, 'name' => 'Alpha', 'display' => 'Alpha (65000:100)']), ['refs' => ['networks' => ['by_tag' => []]]]);

    expect($payload)->not->toHaveKey('network_id')
        ->and($payload['description'])->toBe('"status" : "active"<br>"vrf" : "Alpha (65000:100)"');
});

it('rattache un préfixe à son VRF et un préfixe global à aucun réseau, quand les réseaux sont gérés', function () {
    $context = ['refs' => ['networks' => ['by_tag' => ['1' => 31]]]];
    $mapper = new PrefixMapper;

    $inVrf = $mapper->map(prefixWithVrf(['id' => 1, 'name' => 'Alpha']), $context);
    $global = $mapper->map(prefixWithVrf(null), $context);

    expect($inVrf['network_id'])->toBe(31)
        ->and($inVrf['description'])->not->toContain('vrf')
        ->and($global)->toHaveKey('network_id', null);
});

it('laisse network_id inchangé et prévient si le VRF manque dans Mercator', function () {
    config(['netbox.sync.networks' => true]);
    $logs = captureLogs();

    $payload = (new PrefixMapper)->map(prefixWithVrf(['id' => 5, 'name' => 'Echo', 'display' => 'Echo']), ['endpoint' => 'subnetworks', 'refs' => ['networks' => ['by_tag' => []]]]);

    expect($payload)->not->toHaveKey('network_id')
        ->and($logs->where('level', 'warning')->pluck('message')->all())
        ->toBe(["[subnetworks] VRF NetBox « Echo » (#5) introuvable dans Mercator — référence laissée vide (synchronisez d'abord le type networks)"]);
});

it('rattache les préfixes aux réseaux créés dans le même run, y compris en dry-run', function (bool $dryRun) {
    $service = app(NetboxSyncService::class);
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient(['ipam/vrfs' => netboxFixture('netbox_vrfs'), 'ipam/prefixes' => [prefixWithVrf(['id' => 6, 'name' => 'Shared'])]]);
    $logs = captureLogs();

    $service->sync($netbox, $mercator, app(VrfSyncHandler::class), $dryRun);
    $service->sync($netbox, $mercator, app(PrefixSyncHandler::class), $dryRun);

    if ($dryRun) {
        expect($logs->pluck('message')->implode("\n"))->toContain('"network_id":-6');
    } else {
        expect($mercator->byName('subnetworks')['10.0.0.0/24']['network_id'])->toBe($mercator->byName('networks')['Shared']['id']);
    }
})->with(['écriture' => false, 'dry-run' => true]);
