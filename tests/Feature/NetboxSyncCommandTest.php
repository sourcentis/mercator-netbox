<?php

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use Illuminate\Support\Facades\Artisan;

// ── Commande netbox:sync : options, connexions, ordre des types ──────────────

beforeEach(function () {
    config([
        'netbox.sync.dry_run' => false,
        'netbox.sync.orphans' => 'delete',
        'netbox.sync.networks' => false,
        'netbox.filters' => ['sites' => [], 'tenants' => [], 'tags' => []],
        'netbox.mercator.perimeter_id' => null,
    ]);
});

function mockClients(?Throwable $netboxError = null, ?bool $perimeterExists = true): void
{
    test()->mock(NetboxClientInterface::class, function ($mock) use ($netboxError) {
        $status = $mock->shouldReceive('status');
        $netboxError ? $status->andThrow($netboxError) : $status->andReturn(netboxFixture('netbox_status'));
        $mock->shouldReceive('getAll')->andReturn([]);
    });

    test()->mock(MercatorClientInterface::class, function ($mock) use ($perimeterExists) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getAll')->andReturn([]);
        $mock->shouldReceive('perimeterExists')->andReturn($perimeterExists);
    });
}

/**
 * Sections "─── <type> ───" affichées, dans l'ordre.
 */
function executedTypes(string $output): array
{
    preg_match_all('/─── ([a-z_]+) ───/u', $output, $m);

    return $m[1];
}

it('affiche la version de NetBox et termine sans erreur', function () {
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['sites']])
        ->expectsOutputToContain('NetBox connecté (version 4.7.6)')
        ->expectsOutputToContain('Mercator connecté')
        ->assertExitCode(0);
});

it('échoue proprement si NetBox est injoignable ou le jeton refusé', function () {
    mockClients(new RuntimeException('Jeton NetBox refusé (HTTP 403) — Invalid v2 token'));

    $this->artisan('netbox:sync')
        ->expectsOutputToContain('Échec de la connexion : Jeton NetBox refusé (HTTP 403)')
        ->assertExitCode(1);
});

it('exécute la synchronisation complète dans l\'ordre imposé', function () {
    mockClients();

    Artisan::call('netbox:sync');

    expect(executedTypes(Artisan::output()))->toBe([
        'sites', 'locations', 'racks', 'tenant_groups', 'tenants', 'owner_groups', 'owners',
        'vlans', 'subnetworks',
        'physical_switches', 'physical_routers', 'physical_security_devices', 'physical_servers',
        'storage_devices', 'wifi_terminals', 'peripherals', 'phones', 'workstations',
        'clusters', 'logical_servers', 'vm_links', 'cluster_links', 'physical_links',
    ]);
});

it('ajoute networks quand NETBOX_SYNC_NETWORKS=true', function () {
    config(['netbox.sync.networks' => true]);
    mockClients();

    Artisan::call('netbox:sync');

    expect(executedTypes(Artisan::output()))->toContain('networks');
});

it('remet les --type dans l\'ordre imposé et ajoute les liens couverts', function () {
    mockClients();

    Artisan::call('netbox:sync', ['--type' => ['logical_servers', 'clusters,sites']]);

    expect(executedTypes(Artisan::output()))->toBe(['sites', 'clusters', 'logical_servers', 'vm_links']);
});

it('signale un type inconnu', function () {
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['sites', 'computers']])
        ->expectsOutputToContain('Type inconnu : computers')
        ->assertExitCode(0);
});

it('échoue si aucun type valide n\'est demandé', function () {
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['computers']])
        ->expectsOutputToContain('Aucun type à synchroniser')
        ->assertExitCode(1);
});

it('annonce le mode dry-run (option ou SYNC_DRY_RUN)', function (array $options, bool $configDryRun) {
    config(['netbox.sync.dry_run' => $configDryRun]);
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['sites'], ...$options])
        ->expectsOutputToContain('Mode DRY-RUN')
        ->assertExitCode(0);
})->with([
    'option' => [['--dry-run' => true], false],
    'configuration' => [[], true],
]);

it('refuse une valeur de NETBOX_ORPHANS invalide', function () {
    config(['netbox.sync.orphans' => 'purge']);
    mockClients();

    $this->artisan('netbox:sync')
        ->expectsOutputToContain('NETBOX_ORPHANS invalide : « purge »')
        ->assertExitCode(1);
});

it('affiche les filtres actifs, --site et --tenant prioritaires sur la configuration', function () {
    config(['netbox.filters' => ['sites' => ['dm-akron'], 'tenants' => ['cyberdyne'], 'tags' => ['prod']]]);
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['sites'], '--site' => 'dm-camden,dm-nashua'])
        ->expectsOutputToContain('Filtres NetBox : site=dm-camden,dm-nashua tenant=cyberdyne tag=prod')
        ->assertExitCode(0);
});

// ── Périmètre Mercator ───────────────────────────────────────────────────────

it('affiche le périmètre Mercator, --perimeter prioritaire sur MERCATOR_PERIMETER_ID', function () {
    config(['netbox.mercator.perimeter_id' => 4]);
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['sites']])
        ->expectsOutputToContain('Périmètre Mercator : 4')
        ->assertExitCode(0);
    $this->artisan('netbox:sync', ['--type' => ['sites'], '--perimeter' => '6'])
        ->expectsOutputToContain('Périmètre Mercator : 6')
        ->assertExitCode(0);
});

it('refuse une valeur de --perimeter non numérique', function () {
    mockClients();

    $this->artisan('netbox:sync', ['--perimeter' => 'abc'])
        ->expectsOutputToContain('Option --perimeter invalide')
        ->assertExitCode(1);
});

it('échoue si le périmètre Mercator n\'existe pas', function () {
    mockClients(perimeterExists: false);

    $this->artisan('netbox:sync', ['--perimeter' => '9'])
        ->expectsOutputToContain('Le périmètre Mercator 9 n\'existe pas')
        ->assertExitCode(1);
});

it('poursuit si l\'existence du périmètre n\'est pas vérifiable (permission manquante)', function () {
    mockClients(perimeterExists: null);
    $logs = captureLogs();

    $this->artisan('netbox:sync', ['--type' => ['sites'], '--perimeter' => '9'])->assertExitCode(0);

    expect($logs->pluck('message')->implode("\n"))->toContain('Existence du périmètre Mercator 9 non vérifiable');
});

it('refuse un rôle de device routé vers plusieurs types', function () {
    config(['netbox.device_roles.physical_servers' => ['server', 'pdu']]);
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['physical_servers']])
        ->expectsOutputToContain('Rôle de device « pdu » routé vers plusieurs types (physical_servers, peripherals)')
        ->assertExitCode(1);
});

it('ignore un type de device sans rôle routé', function () {
    config(['netbox.device_roles.workstations' => []]);
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['workstations']])
        ->expectsOutputToContain('Aucun rôle de device routé vers ce type')
        ->assertExitCode(0);
});

it('signale en fin de run les devices sans routage', function () {
    $logs = captureLogs();
    test()->mock(NetboxClientInterface::class, function ($mock) {
        $mock->shouldReceive('status')->andReturn(netboxFixture('netbox_status'));
        $mock->shouldReceive('getAll')->andReturn([
            ['id' => 1, 'name' => 'tor1', 'status' => ['value' => 'active'], 'role' => ['slug' => 'tor-switch', 'name' => 'ToR Switch']],
        ]);
    });
    test()->mock(MercatorClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate', 'perimeterExists');
        $mock->shouldReceive('getAll')->andReturn([]);
    });

    $this->artisan('netbox:sync', ['--type' => ['physical_switches', 'physical_routers']])->assertExitCode(0);

    expect($logs->pluck('message')->filter(fn ($m) => str_contains($m, 'sans routage'))->values()->all())
        ->toBe(['[devices] 1 device(s) sans routage, ignoré(s) — rôles : tor-switch (1). Routez-les avec NETBOX_DEVICE_ROLES_<TYPE>.']);
});

it('exécute les liens VM et cluster après les objets et affiche leurs compteurs', function () {
    mockClients();

    $this->artisan('netbox:sync', ['--type' => ['logical_servers', 'clusters']])
        ->expectsOutputToContain('─── clusters ───')
        ->expectsOutputToContain('─── vm_links ───')
        ->expectsOutputToContain('~0 mis à jour  =0 inchangés  0 ignorés  0 erreurs')
        ->assertExitCode(0);
});
