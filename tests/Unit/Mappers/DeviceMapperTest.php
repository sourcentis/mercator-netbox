<?php

use App\Services\Netbox\Mappers\DeviceMapper;

function device(int $id): array
{
    return collect(netboxFixture('netbox_devices'))->firstWhere('id', $id);
}

function deviceRefs(): array
{
    return ['refs' => [
        'sites' => ['by_tag' => ['2' => 12, '21' => 30], 'by_name' => []],
        'buildings' => ['by_tag' => ['1' => ['id' => 40, 'site_id' => 30]], 'by_name' => []],
        'bays' => ['by_tag' => ['1' => 10, '16' => 16]],
    ]];
}

it('mappe un routeur : rôle, fabricant, modèle, site et baie', function () {
    $payload = (new DeviceMapper)->map(device(1), deviceRefs(), 'physical-routers');

    expect($payload)->toMatchArray([
        'name' => 'dmi01-akron-rtr01',
        'type' => 'Router',
        'manufacturer' => 'Cisco',
        'model' => 'ISR 1111-8P',
        'serial_number' => null,
        'site_id' => 12,
        'building_id' => null,
        'bay_id' => 10,
    ])->and($payload)->not->toHaveKeys(['address_ip', 'operating_system', 'vendor'])
        ->and($payload['description'])
        ->toContain('"platform" : "Cisco IOS"')->toContain('"position" : "4"')->toContain('"face" : "Front"')
        ->not->toContain('"role"')->not->toContain('"device_type"')->not->toContain('"rack"');
});

it('rattache un switch à sa location et à sa baie', function () {
    $payload = (new DeviceMapper)->map(device(96), deviceRefs(), 'physical-switches');

    expect($payload)->toMatchArray(['name' => 'ncsu-coreswitch1', 'type' => 'Core Switch', 'site_id' => 30, 'building_id' => 40, 'bay_id' => 16]);
});

it('nomme un device sans nom par son display NetBox', function (int $id, string $name) {
    expect((new DeviceMapper)->map(device($id), deviceRefs(), 'peripherals')['name'])->toBe($name);
})->with([
    'patch panel' => [74, 'Panduit 48-Port Patch Panel (74)'],
    'membre de virtual chassis' => [98, 'r105-torsw:1'],
]);

it('se rabat sur « <modèle> #<id> » sans nom ni display', function () {
    $payload = (new DeviceMapper)->map(['id' => 7, 'name' => null, 'device_type' => ['model' => 'QFX5100']], deviceRefs(), 'physical-switches');

    expect($payload['name'])->toBe('QFX5100 #7');
});

it('utilise vendor / product pour les périphériques et les bornes wifi', function (string $endpoint, bool $bay) {
    $payload = (new DeviceMapper)->map(device(74), deviceRefs(), $endpoint);

    expect($payload)->toMatchArray(['vendor' => 'Panduit', 'product' => '48-Port Patch Panel'])
        ->and($payload)->not->toHaveKeys(['manufacturer', 'model'])
        ->and(array_key_exists('bay_id', $payload))->toBe($bay);
})->with([
    'peripherals' => ['peripherals', true],
    'wifi-terminals' => ['wifi-terminals', false],
]);

it('n\'envoie bay_id qu\'aux endpoints qui en ont un, et laisse alors le rack en description', function () {
    $payload = (new DeviceMapper)->map(device(1), deviceRefs(), 'phones');

    expect($payload)->not->toHaveKey('bay_id')
        ->and($payload['description'])->toContain('"rack" : "Comms closet"');
});

it('reporte les IP primaires (sans préfixe) et la plateforme selon l\'endpoint', function () {
    $item = device(1) + [];
    $item['primary_ip4'] = ['id' => 1, 'address' => '10.1.2.3/24', 'display' => '10.1.2.3/24'];
    $item['primary_ip6'] = ['id' => 2, 'address' => '2001:db8::1/64', 'display' => '2001:db8::1/64'];
    $mapper = new DeviceMapper;

    $server = $mapper->map($item, deviceRefs(), 'physical-servers');
    $switch = $mapper->map($item, deviceRefs(), 'physical-switches');

    expect($server)->toMatchArray(['address_ip' => '10.1.2.3, 2001:db8::1', 'operating_system' => 'Cisco IOS'])
        ->and($server['description'])->not->toContain('primary_ip')->not->toContain('platform')
        ->and($switch)->not->toHaveKeys(['address_ip', 'operating_system'])
        ->and($switch['description'])->toContain('"primary_ip4" : "10.1.2.3/24"')->toContain('"platform" : "Cisco IOS"');
});

it('reporte numéro de série et numéro d\'inventaire', function () {
    $payload = (new DeviceMapper)->map(['id' => 1, 'name' => 'srv1', 'serial' => ' SN123 ', 'asset_tag' => 'INV-42'], deviceRefs(), 'physical-servers');

    expect($payload['serial_number'])->toBe('SN123')
        ->and($payload['description'])->toBe('"asset_tag" : "INV-42"');
});

it('refuse un endpoint inconnu', function () {
    (new DeviceMapper)->map(device(1), deviceRefs(), 'routers');
})->throws(InvalidArgumentException::class);
