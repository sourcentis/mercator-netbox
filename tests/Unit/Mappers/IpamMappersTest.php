<?php

use App\Services\Netbox\Mappers\PrefixMapper;
use App\Services\Netbox\Mappers\VlanMapper;

it('mappe un VLAN NetBox réel : numéro, rôle, site en description', function () {
    $payload = (new VlanMapper)->map(netboxFixture('netbox_vlans')[0], []);

    expect($payload)->toBe([
        'name' => 'Data',
        'vlan_id' => 100,
        'type' => 'Access - Data',
        'description' => '"site" : "DM-Akron"<br>"tenant" : "Dunder-Mifflin, Inc."<br>"status" : "Active"',
    ]);
});

it('complète un nom de VLAN trop court pour Mercator par son numéro', function (string $name, string $expected) {
    expect((new VlanMapper)->map(['id' => 1, 'name' => $name, 'vid' => 10], [])['name'])->toBe($expected);
})->with([
    'nom numérique' => ['10', '10 (vid 10)'],
    'une lettre' => ['A', 'A (vid 10)'],
    'vide' => ['', 'VLAN 10'],
    'assez long' => ['DMZ', 'DMZ'],
]);

it('mappe un préfixe NetBox réel : adresse, VLAN et parent résolus', function () {
    $prefix = collect(netboxFixture('netbox_prefixes'))->firstWhere('id', 8); // 10.112.129.0/24, VLAN #1

    $payload = (new PrefixMapper)->map($prefix, [
        'refs' => ['vlans' => ['by_tag' => ['1' => 41]], 'subnetworks' => ['by_tag' => ['60' => 77]]],
        'parents' => ['8' => '60'],
    ]);

    expect($payload)->toMatchArray([
        'name' => '10.112.129.0/24',
        'address' => '10.112.129.0/24',
        'type' => 'Access - Data',
        'vlan_id' => 41,
        'subnetwork_id' => 77,
    ])->and($payload['description'])->toBe('"scope" : "DM-Akron"<br>"tenant" : "Dunder-Mifflin, Inc."<br>"status" : "Active"');
});

it('reporte le VRF dans la description et laisse vides VLAN et parent absents', function () {
    $prefix = collect(netboxFixture('netbox_prefixes'))->firstWhere('id', 75); // 172.16.0.0/16, VRF Alpha

    $payload = (new PrefixMapper)->map($prefix, ['refs' => ['vlans' => ['by_tag' => []], 'subnetworks' => ['by_tag' => []]]]);

    expect($payload)->toMatchArray(['vlan_id' => null, 'subnetwork_id' => null, 'type' => null])
        ->and($payload['description'])->toContain('"vrf" : "Alpha (65000:100)"')->not->toContain('family');
});

it('signale une seule fois un VLAN introuvable dans Mercator', function () {
    $logs = captureLogs();
    $mapper = new PrefixMapper;
    $prefix = collect(netboxFixture('netbox_prefixes'))->firstWhere('id', 8);
    $context = ['endpoint' => 'subnetworks', 'refs' => ['vlans' => ['by_tag' => []], 'subnetworks' => ['by_tag' => []]]];

    $mapper->map($prefix, $context);
    $mapper->map($prefix, $context);

    expect($logs->where('level', 'warning')->pluck('message')->all())
        ->toBe(['[subnetworks] VLAN NetBox « Data (100) » (#1) introuvable dans Mercator — référence laissée vide (synchronisez d\'abord le type vlans)']);
});
