<?php

use App\Services\Netbox\Handlers\Entities\OwnerGroupSyncHandler;
use App\Services\Netbox\Handlers\Entities\OwnerSyncHandler;
use App\Services\Netbox\Handlers\Entities\TenantGroupSyncHandler;
use App\Services\Netbox\Handlers\Entities\TenantSyncHandler;
use App\Services\Netbox\NetboxSyncService;
use App\Services\Netbox\SyncFilters;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

function entityNetbox(array $overrides = []): FakeNetboxClient
{
    return new FakeNetboxClient($overrides + [
        'tenancy/tenant-groups' => netboxFixture('netbox_tenant_groups'),
        'tenancy/tenants' => netboxFixture('netbox_tenants'),
        'users/owner-groups' => netboxFixture('netbox_owner_groups'),
        'users/owners' => netboxFixture('netbox_owners'),
    ]);
}

function syncEntities(FakeNetboxClient $netbox, FakeMercatorClient $mercator, bool $dryRun = false, ?SyncFilters $filters = null): array
{
    $service = app(NetboxSyncService::class);
    $stats = [];
    foreach ([TenantGroupSyncHandler::class, TenantSyncHandler::class, OwnerGroupSyncHandler::class, OwnerSyncHandler::class] as $class) {
        $stats[$class] = $service->sync($netbox, $mercator, app($class), $dryRun, filters: $filters);
    }

    return $stats;
}

it('crée les Entités des tenants, owners et de leurs groupes, rattachées à leur groupe', function () {
    $mercator = new FakeMercatorClient;

    syncEntities(entityNetbox(), $mercator);

    $entities = $mercator->byName('entities');
    expect($entities['Customers'])->toMatchArray(['type' => 'Groupe de tenants NetBox', 'parent_entity_id' => null, 'ext_refs' => '{NETBOX-TENANTGROUP}1'])
        ->and($entities['Cyberdyne Systems'])->toMatchArray(['type' => 'Tenant NetBox', 'parent_entity_id' => $entities['Customers']['id'], 'ext_refs' => '{NETBOX-TENANT}7'])
        ->and($entities['Cyberdyne Systems']['description'])->toBe('"cust_id" : "CYB01"')
        ->and($entities['Exploitation'])->toMatchArray(['type' => "Groupe d'owners NetBox", 'ext_refs' => '{NETBOX-OWNERGROUP}1'])
        ->and($entities['Équipe réseau'])->toMatchArray(['type' => 'Owner NetBox', 'parent_entity_id' => $entities['Exploitation']['id'], 'ext_refs' => '{NETBOX-OWNER}1'])
        ->and($entities['Équipe réseau']['description'])->toBe('Réseau LAN / WAN<br>"users" : "admin"')
        ->and($entities['Dunder-Mifflin, Inc.']['description'])->toContain('"owner" : "Initech"');
});

it('partage l\'Entité d\'un tenant et d\'un owner homonymes, sans réécriture d\'un run à l\'autre', function () {
    $mercator = new FakeMercatorClient;
    $netbox = entityNetbox();

    syncEntities($netbox, $mercator);
    $mercator->writes = [];
    $stats = syncEntities($netbox, $mercator);

    $initech = $mercator->byName('entities')['Initech'];
    expect($initech)->toMatchArray(['type' => 'Tenant NetBox', 'ext_refs' => '{NETBOX-TENANT}1|{NETBOX-OWNER}4'])
        ->and(collect($mercator->byName('entities'))->where('name', 'Initech'))->toHaveCount(1)
        ->and($mercator->writes)->toBe([])
        // Initech est compté une fois par modèle (tenant et owner).
        ->and(array_sum(array_column($stats, 'unchanged')))->toBe(count($mercator->data['entities']) + 1);
});

it('reprend une Entité existante par son nom et préserve ses références', function () {
    $mercator = new FakeMercatorClient(['entities' => [['id' => 50, 'name' => 'Initech', 'type' => null, 'ext_refs' => '{GLPI-Entity}3', 'description' => null, 'parent_entity_id' => null]]]);

    syncEntities(entityNetbox(), $mercator);

    expect($mercator->data['entities'][50]['ext_refs'])->toBe('{GLPI-Entity}3|{NETBOX-TENANT}1|{NETBOX-OWNER}4');
});

it('ne supprime ni ne renomme jamais une Entité, et signale celles disparues de NetBox', function () {
    config(['netbox.sync.orphans' => 'delete']);
    $mercator = new FakeMercatorClient(['entities' => [
        ['id' => 60, 'name' => 'Ancien tenant', 'ext_refs' => '{NETBOX-TENANT}99'],
        ['id' => 61, 'name' => 'Entité manuelle', 'ext_refs' => null],
    ]]);
    $logs = captureLogs();

    $stats = syncEntities(entityNetbox(), $mercator);

    expect($mercator->data['entities'][60]['name'])->toBe('Ancien tenant')
        ->and($mercator->data['entities'][61]['name'])->toBe('Entité manuelle')
        ->and(array_sum(array_column($stats, 'deleted')) + array_sum(array_column($stats, 'marked_old')))->toBe(0)
        ->and($logs->where('level', 'warning')->pluck('message')->all())
        ->toBe(['[entities] « Ancien tenant » : {NETBOX-TENANT}99 absent de NetBox — objet conservé (jamais supprimé par le connecteur), à vérifier']);
});

it('filtre les tenants par --tenant sans toucher aux autres', function () {
    $tenants = netboxFixture('netbox_tenants');
    $mercator = new FakeMercatorClient(['entities' => [['id' => 70, 'name' => 'Cyberdyne Systems', 'ext_refs' => '{NETBOX-TENANT}7']]]);
    $logs = captureLogs();
    $netbox = entityNetbox(['tenancy/tenants' => fn ($params) => isset($params['slug'])
        ? array_values(array_filter($tenants, fn ($t) => in_array($t['slug'], (array) $params['slug'], true)))
        : $tenants,
    ]);

    syncEntities($netbox, $mercator, filters: new SyncFilters(tenants: ['initech']));

    expect($mercator->byName('entities'))->toHaveKeys(['Initech', 'Cyberdyne Systems'])->not->toHaveKey('Dunder-Mifflin, Inc.')
        ->and($logs->where('level', 'warning'))->toBeEmpty();
});

it('résout les groupes créés plus tôt dans le run en dry-run', function () {
    $mercator = new FakeMercatorClient;
    $logs = captureLogs();

    syncEntities(entityNetbox(), $mercator, dryRun: true);

    expect($mercator->writes)->toBe([])
        ->and($logs->where('level', 'warning'))->toBeEmpty()
        ->and($logs->pluck('message')->implode("\n"))->toContain('CREATE Équipe réseau — payload: {"name":"Équipe réseau","type":"Owner NetBox","parent_entity_id":-1');
});
