<?php

use App\Services\Netbox\Mappers\ClusterMapper;
use App\Services\Netbox\Mappers\VirtualMachineMapper;

it('mappe un cluster NetBox réel : type et groupe', function () {
    $payload = (new ClusterMapper)->map(netboxFixture('netbox_clusters')[0], []);

    expect($payload)->toMatchArray(['name' => 'DO-AMS3', 'type' => 'DigitalOcean'])
        ->and($payload['description'])->toBe('"group" : "EMEA"<br>"status" : "Active"');
});

it('reporte la portée d\'un cluster dans la description', function () {
    $payload = (new ClusterMapper)->map([
        'id' => 1, 'name' => 'vSphere-Paris', 'type' => ['name' => 'VMware vSphere'],
        'scope_type' => 'dcim.site', 'scope_id' => 4, 'scope' => ['id' => 4, 'name' => 'Paris', 'slug' => 'paris'],
    ], []);

    expect($payload['description'])->toBe('"scope" : "Paris"');
});

it('mappe une VM NetBox réelle', function () {
    $payload = (new VirtualMachineMapper)->map(netboxFixture('netbox_virtual_machines')[0], []);

    expect($payload)->toMatchArray([
        'name' => 'vm1',
        'type' => 'Application Server',
        'operating_system' => 'Ubuntu Linux 20.04',
        'address_ip' => null, 'cpu' => null, 'memory' => null, 'disk' => null,
        'active' => true,
    ])->and($payload['description'])->toContain('"cluster" : "DO-AMS3"')->not->toContain('platform')->not->toContain('"role"');
});

it('convertit vCPU, mémoire (Mo → Go, base 1024) et disque (Mo → Go entier, base 1000)', function (array $vm, array $expected) {
    $payload = (new VirtualMachineMapper)->map(['id' => 1, 'name' => 'vm', 'status' => ['value' => 'active']] + $vm, []);

    expect(array_intersect_key($payload, $expected))->toBe($expected);
})->with([
    'valeurs courantes' => [['vcpus' => 4.0, 'memory' => 8192, 'disk' => 100000], ['cpu' => '4', 'memory' => '8', 'disk' => 100]],
    'fractions' => [['vcpus' => '0.50', 'memory' => 1536, 'disk' => 2500], ['cpu' => '0.5', 'memory' => '1.5', 'disk' => 3]],
    'petites valeurs' => [['vcpus' => 1, 'memory' => 512, 'disk' => 300], ['cpu' => '1', 'memory' => '0.5', 'disk' => 1]],
    'nulles' => [['vcpus' => 0, 'memory' => null, 'disk' => 0], ['cpu' => null, 'memory' => null, 'disk' => null]],
]);

it('reporte les IP primaires et le statut actif', function () {
    $payload = (new VirtualMachineMapper)->map([
        'id' => 1, 'name' => 'vm', 'status' => ['value' => 'offline', 'label' => 'Offline'],
        'primary_ip4' => ['address' => '10.0.0.5/24'], 'primary_ip6' => null,
    ], []);

    expect($payload)->toMatchArray(['address_ip' => '10.0.0.5', 'active' => false])
        ->and($payload['description'])->toBe('"status" : "Offline"');
});
