<?php

use App\Services\Netbox\Links\PhysicalLinkSyncService;
use App\Services\Netbox\SyncFilters;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

/** Devices Mercator tagués : NetBox #1 (switch), #14 (serveur), #13 (routeur), #27 (PDU). */
function linkDevices(array $extra = []): array
{
    return array_merge_recursive([
        'physical-switches' => [['id' => 10, 'name' => 'dmi01-akron-sw01', 'ext_refs' => '{NETBOX}1']],
        'physical-servers' => [['id' => 20, 'name' => 'srv-14', 'ext_refs' => '{NETBOX}14']],
        'physical-routers' => [['id' => 30, 'name' => 'dmi01-yonkers-rtr01', 'ext_refs' => '{NETBOX}13']],
        'peripherals' => [['id' => 40, 'name' => 'pdu-27', 'ext_refs' => '{NETBOX}27']],
        'physical-links' => [],
    ], $extra);
}

function cableEnd(string $type, int $device, string $port): array
{
    return ['object_type' => $type, 'object_id' => random_int(1000, 9999), 'object' => ['name' => $port, 'device' => ['id' => $device, 'name' => "dev{$device}"]]];
}

function nbCable(int $id, array $a, array $b, array $extra = []): array
{
    return $extra + ['id' => $id, 'type' => 'cat6', 'color' => '', 'status' => ['value' => 'connected'], 'label' => '', 'a_terminations' => $a, 'b_terminations' => $b];
}

function syncLinks(FakeMercatorClient $mercator, array $cables, bool $dryRun = false, ?SyncFilters $filters = null, ?callable $responder = null): array
{
    return app(PhysicalLinkSyncService::class)->sync(new FakeNetboxClient(['dcim/cables' => $responder ?? $cables]), $mercator, $dryRun, filters: $filters);
}

it('crée un lien par câble réel entre devices de types différents, et ignore circuits et alimentation', function () {
    $mercator = new FakeMercatorClient(linkDevices());

    $stats = syncLinks($mercator, netboxFixture('netbox_cables'));

    expect($stats)->toMatchArray(['created' => 1, 'skipped' => 2, 'errors' => 0]);
    $link = array_values($mercator->data['physical-links'])[0];
    expect($link)->toMatchArray([
        'physical_switch_src_id' => 10,
        'physical_server_dest_id' => 20,
        'physical_switch_dest_id' => null,
        'type' => 'cat5e',
        'ext_refs' => '{NETBOX}35',
    ])->and($link['src_port'])->not->toBeNull()
        ->and($link['color'])->toMatch('/^#[0-9a-f]{6}$/');
});

it('synchronise les câbles d\'alimentation sur option', function () {
    config(['netbox.sync.power_cables' => true]);
    $mercator = new FakeMercatorClient(linkDevices());

    $stats = syncLinks($mercator, netboxFixture('netbox_cables'));

    expect($stats)->toMatchArray(['created' => 2, 'skipped' => 1]);
});

it('est idempotent et préserve les références des autres sources', function () {
    $mercator = new FakeMercatorClient(linkDevices());
    $cables = [nbCable(5, [cableEnd('dcim.interface', 1, 'Gi1/0/1')], [cableEnd('dcim.interface', 14, 'eth0')], ['color' => 'FF5722'])];

    syncLinks($mercator, $cables);
    $id = array_key_first($mercator->data['physical-links']);
    $mercator->data['physical-links'][$id]['ext_refs'] = '{GLPI}77|{NETBOX}5';
    $mercator->writes = [];

    $stats = syncLinks($mercator, $cables);

    expect($stats)->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => 1])
        ->and($mercator->writes)->toBe([])
        ->and($mercator->data['physical-links'][$id]['color'])->toBe('#ff5722');
});

it('remet à null l\'ancienne extrémité quand un device change de type', function () {
    $mercator = new FakeMercatorClient(linkDevices(['physical-links' => [[
        'id' => 1, 'ext_refs' => '{NETBOX}5', 'physical_router_src_id' => 30, 'physical_server_dest_id' => 20, 'src_port' => 'Gi1/0/1', 'dest_port' => 'eth0',
    ]]]));

    syncLinks($mercator, [nbCable(5, [cableEnd('dcim.interface', 1, 'Gi1/0/1')], [cableEnd('dcim.interface', 14, 'eth0')])]);

    expect($mercator->data['physical-links'][1])->toMatchArray(['physical_router_src_id' => null, 'physical_switch_src_id' => 10, 'physical_server_dest_id' => 20]);
});

it('découpe un câble breakout en paires taguées, et ignore un breakout déséquilibré', function () {
    $mercator = new FakeMercatorClient(linkDevices());
    $logs = captureLogs();

    $stats = syncLinks($mercator, [
        nbCable(7, [cableEnd('dcim.interface', 1, 'Te1'), cableEnd('dcim.interface', 1, 'Te2')], [cableEnd('dcim.interface', 14, 'p1'), cableEnd('dcim.interface', 14, 'p2')]),
        nbCable(8, [cableEnd('dcim.interface', 1, 'Te3')], [cableEnd('dcim.interface', 14, 'p3'), cableEnd('dcim.interface', 14, 'p4')]),
    ]);

    expect($stats)->toMatchArray(['created' => 2, 'skipped' => 1])
        ->and(array_column($mercator->data['physical-links'], 'ext_refs', 'dest_port'))->toBe(['p1' => '{NETBOX}7', 'p2' => '{NETBOX-CABLE-2}7'])
        ->and($logs->where('level', 'warning')->pluck('message')->implode(''))->toContain('Câble #8 : nombre de terminaisons différent');

    $mercator->writes = [];
    expect(syncLinks($mercator, [nbCable(7, [cableEnd('dcim.interface', 1, 'Te1'), cableEnd('dcim.interface', 1, 'Te2')], [cableEnd('dcim.interface', 14, 'p1'), cableEnd('dcim.interface', 14, 'p2')])]))
        ->toMatchArray(['unchanged' => 2, 'created' => 0, 'deleted' => 0]);
});

it('ignore un câble dont une extrémité n\'est pas dans Mercator', function () {
    $mercator = new FakeMercatorClient(linkDevices());

    $stats = syncLinks($mercator, [nbCable(9, [cableEnd('dcim.interface', 1, 'Gi1')], [cableEnd('dcim.interface', 999, 'eth0')])]);

    expect($stats)->toMatchArray(['created' => 0, 'skipped' => 1]);
});

it('supprime les liens tagués orphelins, jamais les liens non tagués ni ceux hors filtre', function () {
    $mercator = new FakeMercatorClient(linkDevices(['physical-links' => [
        ['id' => 1, 'ext_refs' => '{NETBOX}100', 'description' => ''],
        ['id' => 2, 'ext_refs' => '{GLPI}5', 'description' => ''],
        ['id' => 3, 'ext_refs' => null, 'description' => ''],
        ['id' => 4, 'ext_refs' => '{NETBOX}200', 'description' => ''],
    ]]));
    $inScope = [nbCable(5, [cableEnd('dcim.interface', 1, 'Gi1')], [cableEnd('dcim.interface', 14, 'eth0')])];

    $stats = syncLinks($mercator, [], filters: new SyncFilters(sites: ['dm-akron']), responder: fn ($params) => isset($params['site'])
        ? $inScope
        : [...$inScope, ['id' => 200, 'status' => ['value' => 'connected']]]);

    expect($stats)->toMatchArray(['created' => 1, 'deleted' => 1])
        ->and(array_keys($mercator->data['physical-links']))->toContain(2, 3, 4)->not->toContain(1);
});

it('marque [OLD] la description d\'un lien orphelin en mode old', function () {
    config(['netbox.sync.orphans' => 'old']);
    $mercator = new FakeMercatorClient(linkDevices(['physical-links' => [['id' => 1, 'ext_refs' => '{NETBOX}100', 'description' => 'baie 3']]]));

    expect(syncLinks($mercator, []))->toMatchArray(['marked_old' => 1])
        ->and($mercator->data['physical-links'][1]['description'])->toBe('[OLD] baie 3');
});

it('n\'écrit rien en dry-run', function () {
    $mercator = new FakeMercatorClient(linkDevices(['physical-links' => [['id' => 1, 'ext_refs' => '{NETBOX}100']]]));

    $stats = syncLinks($mercator, [nbCable(5, [cableEnd('dcim.interface', 1, 'Gi1')], [cableEnd('dcim.interface', 14, 'eth0')])], dryRun: true);

    expect($stats)->toMatchArray(['created' => 1, 'deleted' => 1])->and($mercator->writes)->toBe([]);
});
