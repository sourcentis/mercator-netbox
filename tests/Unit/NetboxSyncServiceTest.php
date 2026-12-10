<?php

use App\Services\Netbox\Handlers\LocationSyncHandler;
use App\Services\Netbox\Handlers\RackSyncHandler;
use App\Services\Netbox\Handlers\SiteSyncHandler;
use App\Services\Netbox\NetboxSyncService;
use App\Services\Netbox\SyncFilters;
use Tests\Support\FakeMercatorClient;
use Tests\Support\FakeNetboxClient;

function nbSite(int $id, string $name, array $extra = []): array
{
    return $extra + ['id' => $id, 'name' => $name, 'slug' => mb_strtolower($name), 'status' => ['value' => 'active', 'label' => 'Active']];
}

function nbLocation(int $id, string $name, int $siteId, ?int $parentId = null, int $depth = 0, string $siteSlug = 'site'): array
{
    return [
        'id' => $id, 'name' => $name, '_depth' => $depth,
        'status' => ['value' => 'active', 'label' => 'Active'],
        'site' => ['id' => $siteId, 'name' => "Site {$siteId}", 'slug' => $siteSlug],
        'parent' => $parentId ? ['id' => $parentId, 'name' => "Loc {$parentId}"] : null,
    ];
}

function runSync(FakeNetboxClient $netbox, FakeMercatorClient $mercator, string $handler, bool $dryRun = false, ?int $perimeterId = null, ?SyncFilters $filters = null): array
{
    return app(NetboxSyncService::class)->sync($netbox, $mercator, app($handler), $dryRun, $perimeterId, $filters);
}

// ── Création, ext_refs, idempotence ──────────────────────────────────────────

it('crée les sites avec ext_refs {NETBOX}<id> et le périmètre', function () {
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler'), nbSite(22, 'Weaver')]]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class, perimeterId: 1);

    expect($stats)->toMatchArray(['created' => 2, 'updated' => 0, 'errors' => 0])
        ->and($mercator->byName('sites')['Butler'])->toMatchArray(['ext_refs' => '{NETBOX}24', 'perimeter_id' => 1]);
});

it('ne réécrit rien au second run (objets inchangés)', function () {
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler', ['facility' => 'BUT'])]]);

    runSync($netbox, $mercator, SiteSyncHandler::class, perimeterId: 1);
    $mercator->writes = [];
    $stats = runSync($netbox, $mercator, SiteSyncHandler::class, perimeterId: 1);

    expect($stats)->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => 1])
        ->and($mercator->writes)->toBe([]);
});

it('considère inchangée une description réécrite par HTMLPurifier côté Mercator', function () {
    // Valeur réellement relue dans Mercator après création (enveloppe <p>, entités)
    $mercator = new FakeMercatorClient(['sites' => [[
        'id' => 10, 'name' => 'Butler', 'ext_refs' => '{NETBOX}24',
        'description' => '<p>"facility" : "B&amp;T &lt;1&gt;"<br />"status" : "Active"</p>',
    ]]]);

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler', ['facility' => 'B&T <1>'])]]), $mercator, SiteSyncHandler::class);

    expect($stats)->toMatchArray(['updated' => 0, 'unchanged' => 1])->and($mercator->writes)->toBe([]);
});

it('détecte un changement de texte malgré le balisage Mercator', function () {
    $mercator = new FakeMercatorClient(['sites' => [[
        'id' => 10, 'name' => 'Butler', 'ext_refs' => '{NETBOX}24',
        'description' => '<p>"status" : "Active"<br>"facility" : "OLD"</p>',
    ]]]);

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler', ['facility' => 'NEW'])]]), $mercator, SiteSyncHandler::class);

    expect($stats['updated'])->toBe(1);
});

it('met à jour un site renommé dans NetBox, retrouvé par son tag', function () {
    $mercator = new FakeMercatorClient(['sites' => [['id' => 5, 'name' => 'Ancien', 'ext_refs' => '{NETBOX}24']]]);
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Nouveau')]]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class);

    expect($stats['updated'])->toBe(1)
        ->and($mercator->data['sites'][5]['name'])->toBe('Nouveau');
});

it('reprend par nom un objet Mercator non tagué et préserve les références des autres sources', function () {
    $mercator = new FakeMercatorClient(['sites' => [['id' => 5, 'name' => 'BUTLER', 'ext_refs' => '{GLPI}12']]]);
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler')]]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class);

    expect($stats)->toMatchArray(['created' => 0, 'updated' => 1])
        ->and($mercator->data['sites'][5])->toMatchArray(['name' => 'Butler', 'ext_refs' => '{GLPI}12|{NETBOX}24']);
});

it('ne reprend jamais par nom un objet tagué d\'un autre id NetBox, et évite le 422', function () {
    $logs = captureLogs();
    // Site NetBox 7 renommé « Paris » ; l'ancien site Mercator « Paris » (NetBox 5) n'est pas encore traité.
    $mercator = new FakeMercatorClient(['sites' => [['id' => 1, 'name' => 'Paris', 'ext_refs' => '{NETBOX}5']]]);
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(7, 'Paris'), nbSite(5, 'Lyon')]]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class);

    expect($stats)->toMatchArray(['created' => 1, 'updated' => 1, 'errors' => 0])
        ->and($mercator->data['sites'][1])->toMatchArray(['name' => 'Lyon', 'ext_refs' => '{NETBOX}5'])
        ->and($mercator->byName('sites'))->toHaveKey('Paris (#7)')
        ->and($logs->where('level', 'warning')->pluck('message')->implode("\n"))->toContain('Nom « Paris » déjà pris');

    // Au run suivant, le nom sans suffixe est libre : il est rétabli.
    runSync($netbox, $mercator, SiteSyncHandler::class);
    expect($mercator->byName('sites'))->toHaveKeys(['Paris', 'Lyon']);
});

it('ignore un tag NetBox d\'un autre modèle ({NETBOX-TENANT}…)', function () {
    $service = app(NetboxSyncService::class);

    expect($service->extractNetboxId('{NETBOX-TENANT}17'))->toBeNull()
        ->and($service->extractNetboxId('{GLPI}3|{NETBOX}17'))->toBe('17')
        ->and($service->extractNetboxId('{NETBOX-TENANT}17', '{NETBOX-TENANT}'))->toBe('17')
        ->and($service->extractNetboxId('{NETBOX}abc'))->toBeNull();
});

// ── Noms ─────────────────────────────────────────────────────────────────────

it('tronque les noms à 64 caractères', function () {
    $logs = captureLogs();
    $mercator = new FakeMercatorClient;
    $long = str_repeat('Établissement ', 6); // 84 caractères

    runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(1, $long)]]), $mercator, SiteSyncHandler::class);

    $name = array_key_first($mercator->byName('sites'));
    expect(mb_strlen($name))->toBeLessThanOrEqual(64)
        ->and($name)->toBe(rtrim(mb_substr($long, 0, 64)))
        ->and($logs->pluck('message')->implode("\n"))->toContain('tronqué à 64 caractères');
});

it('distingue les racks homonymes par le slug de leur site, quel que soit l\'ordre', function () {
    $racks = netboxFixture('netbox_racks'); // 3 × « Comms closet » (dm-akron, dm-albany, dm-binghamton)

    foreach ([$racks, array_reverse($racks)] as $order) {
        $mercator = new FakeMercatorClient;
        $stats = runSync(new FakeNetboxClient(['dcim/racks' => $order]), $mercator, RackSyncHandler::class);

        expect($stats)->toMatchArray(['created' => 6, 'errors' => 0])
            ->and(array_keys($mercator->byName('bays')))->toEqualCanonicalizing([
                'Comms closet (dm-akron)', 'Comms closet (dm-albany)', 'Comms closet (dm-binghamton)',
                'R101', 'R102', 'R103',
            ]);
    }
});

it('passe au libellé « site / location » quand le site ne suffit pas, #id à défaut de location', function () {
    $mercator = new FakeMercatorClient;
    $rack = fn ($id, $loc) => ['id' => $id, 'name' => 'Baie A', 'status' => ['value' => 'active'], 'site' => ['id' => 1, 'slug' => 'paris'], 'location' => $loc];

    runSync(new FakeNetboxClient(['dcim/racks' => [
        $rack(10, ['id' => 1, 'name' => 'Salle 1']),
        $rack(11, ['id' => 2, 'name' => 'Salle 2']),
        $rack(12, null),
    ]]), $mercator, RackSyncHandler::class);

    expect(array_keys($mercator->byName('bays')))->toEqualCanonicalizing(['Baie A (paris / Salle 1)', 'Baie A (paris / Salle 2)', 'Baie A (#12)']);
});

it('suffixe tous les homonymes par #id quand aucun libellé ne les distingue', function () {
    $mercator = new FakeMercatorClient;
    $rack = fn ($id) => ['id' => $id, 'name' => 'Baie A', 'status' => ['value' => 'active'], 'site' => ['id' => 1, 'slug' => 'paris'], 'location' => ['id' => 1, 'name' => 'Salle 1']];

    runSync(new FakeNetboxClient(['dcim/racks' => [$rack(10), $rack(11)]]), $mercator, RackSyncHandler::class);

    expect(array_keys($mercator->byName('bays')))->toEqualCanonicalizing(['Baie A (#10)', 'Baie A (#11)']);
});

it('garde un suffixe d\'homonyme dans la limite de 64 caractères', function () {
    $mercator = new FakeMercatorClient;
    $name = str_repeat('x', 64);
    $rack = fn ($id, $slug) => ['id' => $id, 'name' => $name, 'status' => ['value' => 'active'], 'site' => ['id' => $id, 'slug' => $slug]];

    runSync(new FakeNetboxClient(['dcim/racks' => [$rack(1, 'paris'), $rack(2, 'lyon')]]), $mercator, RackSyncHandler::class);

    expect(array_keys($mercator->byName('bays')))->each(fn ($n) => $n->toEndWith(')')->and(mb_strlen($n->value))->toBe(64));
});

it('calcule les homonymes sur tout NetBox même avec un filtre de site (nom stable)', function () {
    $racks = netboxFixture('netbox_racks');
    $netbox = new FakeNetboxClient(['dcim/racks' => fn ($params) => isset($params['site'])
        ? array_values(array_filter($racks, fn ($r) => in_array($r['site']['slug'], $params['site'], true)))
        : $racks,
    ]);
    $mercator = new FakeMercatorClient;

    runSync($netbox, $mercator, RackSyncHandler::class, filters: new SyncFilters(sites: ['dm-akron']));

    expect(array_keys($mercator->byName('bays')))->toBe(['Comms closet (dm-akron)']);
});

// ── Hiérarchie des locations ─────────────────────────────────────────────────

it('crée les locations parentes avant les enfants et les rattache', function (bool $dryRun) {
    $mercator = new FakeMercatorClient(['sites' => [['id' => 3, 'name' => 'Site 21', 'ext_refs' => '{NETBOX}21']]]);
    $netbox = new FakeNetboxClient(['dcim/locations' => [
        nbLocation(3, 'Salle 1', 21, parentId: 2, depth: 2),
        nbLocation(2, 'Étage 1', 21, parentId: 1, depth: 1),
        nbLocation(1, 'Bâtiment A', 21),
    ]]);

    $logs = captureLogs();
    $stats = runSync($netbox, $mercator, LocationSyncHandler::class, dryRun: $dryRun);

    expect($stats)->toMatchArray(['created' => 3, 'errors' => 0])
        ->and($logs->where('level', 'warning'))->toBeEmpty();

    if ($dryRun) {
        expect($mercator->writes)->toBe([])
            ->and($logs->pluck('message')->implode("\n"))->toContain('"building_id":-1');
    } else {
        $byName = $mercator->byName('buildings');
        expect($byName['Bâtiment A'])->toMatchArray(['site_id' => 3, 'building_id' => null])
            ->and($byName['Étage 1']['building_id'])->toBe($byName['Bâtiment A']['id'])
            ->and($byName['Salle 1']['building_id'])->toBe($byName['Étage 1']['id']);
    }
})->with(['écriture' => false, 'dry-run' => true]);

it('résout en dry-run les sites « créés » par un type précédent du même run', function () {
    $logs = captureLogs();
    $service = app(NetboxSyncService::class); // une instance par run, comme la commande
    $mercator = new FakeMercatorClient;
    $netbox = new FakeNetboxClient([
        'dcim/sites' => [nbSite(21, 'MDF')],
        'dcim/locations' => [nbLocation(1, 'Row 1', 21)],
    ]);

    $service->sync($netbox, $mercator, app(SiteSyncHandler::class), true);
    $service->sync($netbox, $mercator, app(LocationSyncHandler::class), true);

    expect($logs->where('level', 'warning'))->toBeEmpty()
        ->and($logs->pluck('message')->implode("\n"))->toContain('CREATE Row 1 — payload: {"name":"Row 1","description":"\"status\" : \"Active\"","site_id":-21,"building_id":null')
        ->and($mercator->writes)->toBe([]);
});

it('ne reprend par nom un bâtiment Mercator que s\'il est dans le même site', function () {
    $mercator = new FakeMercatorClient([
        'sites' => [['id' => 3, 'name' => 'Site 21', 'ext_refs' => '{NETBOX}21']],
        'buildings' => [['id' => 8, 'name' => 'Row 1', 'site_id' => 99]],
    ]);

    $stats = runSync(new FakeNetboxClient(['dcim/locations' => [nbLocation(1, 'Row 1', 21)]]), $mercator, LocationSyncHandler::class, perimeterId: null);

    // Pas de reprise : création suffixée (#1) pour éviter le 422 — l'ancien est marqué [OLD].
    expect($stats)->toMatchArray(['created' => 1, 'updated' => 0, 'marked_old' => 1, 'errors' => 0])
        ->and($mercator->byName('buildings'))->toHaveKeys(['Row 1 (#1)', '[OLD] Row 1']);
});

// ── Orphelins ────────────────────────────────────────────────────────────────

function orphanFixture(): FakeMercatorClient
{
    return new FakeMercatorClient(['sites' => [
        ['id' => 1, 'name' => 'Gardé', 'ext_refs' => '{NETBOX}1'],
        ['id' => 2, 'name' => 'Disparu', 'ext_refs' => '{NETBOX}2'],
        ['id' => 3, 'name' => 'Manuel', 'ext_refs' => null],
        ['id' => 4, 'name' => 'GLPI', 'ext_refs' => '{GLPI}4'],
        ['id' => 5, 'name' => 'Tenant', 'ext_refs' => '{NETBOX-TENANT}2'],
        ['id' => 6, 'name' => '[OLD] Déjà', 'ext_refs' => ''],
    ]]);
}

it('nettoie les orphelins selon NETBOX_ORPHANS', function (string $mode, array $expected) {
    config(['netbox.sync.orphans' => $mode]);
    $mercator = orphanFixture();

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(1, 'Gardé')]]), $mercator, SiteSyncHandler::class);

    expect(array_keys($mercator->byName('sites')))->toEqualCanonicalizing($expected['names'])
        ->and($stats)->toMatchArray(['deleted' => $expected['deleted'], 'marked_old' => $expected['old']]);
})->with([
    'delete' => ['delete', ['names' => ['Gardé', '[OLD] Manuel', 'GLPI', 'Tenant', '[OLD] Déjà'], 'deleted' => 1, 'old' => 1]],
    'old' => ['old', ['names' => ['Gardé', '[OLD] Disparu', '[OLD] Manuel', 'GLPI', 'Tenant', '[OLD] Déjà'], 'deleted' => 0, 'old' => 2]],
    'keep' => ['keep', ['names' => ['Gardé', 'Disparu', 'Manuel', 'GLPI', 'Tenant', '[OLD] Déjà'], 'deleted' => 0, 'old' => 0]],
]);

it('nettoie un objet exclu par son statut (règle A)', function () {
    config(['netbox.allowed_statuses.default' => ['active']]);
    $mercator = orphanFixture();
    $netbox = new FakeNetboxClient(['dcim/sites' => [nbSite(1, 'Gardé'), nbSite(2, 'Disparu', ['status' => ['value' => 'retired']])]]);

    runSync($netbox, $mercator, SiteSyncHandler::class);

    expect($mercator->byName('sites'))->not->toHaveKey('Disparu');
});

it('conserve un objet hors des filtres de périmètre et ne marque pas les objets non tagués', function () {
    $mercator = orphanFixture();
    $all = [nbSite(1, 'Gardé'), nbSite(2, 'Disparu')];
    $netbox = new FakeNetboxClient(['dcim/sites' => fn ($params) => isset($params['slug'])
        ? array_values(array_filter($all, fn ($s) => in_array($s['slug'], $params['slug'], true)))
        : $all,
    ]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class, filters: new SyncFilters(sites: ['gardé']));

    expect($stats)->toMatchArray(['deleted' => 0, 'marked_old' => 0])
        ->and($mercator->byName('sites'))->toHaveKeys(['Disparu', 'Manuel'])
        ->and($netbox->calls)->toBe([
            ['dcim/sites', ['slug' => ['gardé']]],
            ['dcim/sites', ['fields' => 'id,name,display,status,role,site,location,parent,group,tenant,cluster,scope,vid,prefix,vrf,rd,tags,_depth']],
        ]);
});

it('supprime un objet filtré par périmètre mais absent de NetBox', function () {
    $mercator = orphanFixture();
    $netbox = new FakeNetboxClient(['dcim/sites' => fn ($params) => [nbSite(1, 'Gardé')]]);

    $stats = runSync($netbox, $mercator, SiteSyncHandler::class, filters: new SyncFilters(sites: ['gardé']));

    expect($stats['deleted'])->toBe(1)->and($mercator->byName('sites'))->not->toHaveKey('Disparu');
});

it('n\'écrit rien en dry-run mais compte les opérations', function () {
    $mercator = orphanFixture();

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(1, 'Gardé', ['facility' => 'X']), nbSite(9, 'Nouveau')]]), $mercator, SiteSyncHandler::class, dryRun: true);

    expect($stats)->toMatchArray(['created' => 1, 'updated' => 1, 'deleted' => 1, 'marked_old' => 1])
        ->and($mercator->writes)->toBe([]);
});

// ── Filtres, périmètre, erreurs ──────────────────────────────────────────────

it('envoie les filtres de périmètre propres à chaque type', function (string $handler, string $endpoint, array $expected) {
    $netbox = new FakeNetboxClient;

    runSync($netbox, new FakeMercatorClient, $handler, filters: new SyncFilters(sites: ['paris'], tenants: ['acme'], tags: ['prod']));

    expect($netbox->calls[0])->toBe([$endpoint, $expected]);
})->with([
    'sites' => [SiteSyncHandler::class, 'dcim/sites', ['slug' => ['paris'], 'tenant' => ['acme'], 'tag' => ['prod']]],
    'locations' => [LocationSyncHandler::class, 'dcim/locations', ['site' => ['paris'], 'tenant' => ['acme'], 'tag' => ['prod']]],
    'racks' => [RackSyncHandler::class, 'dcim/racks', ['site' => ['paris'], 'tenant' => ['acme'], 'tag' => ['prod']]],
]);

it('ne filtre pas le statut dans la requête NetBox (400 sur un choix invalide du modèle)', function () {
    config(['netbox.allowed_statuses.default' => ['active', 'retired']]);
    $netbox = new FakeNetboxClient(['dcim/racks' => [
        ['id' => 1, 'name' => 'R1A', 'status' => ['value' => 'active']],
        ['id' => 2, 'name' => 'R2A', 'status' => ['value' => 'planned']],
    ]]);
    $mercator = new FakeMercatorClient;

    runSync($netbox, $mercator, RackSyncHandler::class);

    expect($netbox->calls[0][1])->not->toHaveKey('status')
        ->and(array_keys($mercator->byName('bays')))->toBe(['R1A']);
});

it('ne touche qu\'aux objets du périmètre Mercator synchronisé', function () {
    $mercator = new FakeMercatorClient(['sites' => [
        ['id' => 1, 'name' => 'Butler', 'perimeter_id' => 2, 'ext_refs' => null],
        ['id' => 2, 'name' => 'Ailleurs', 'perimeter_id' => 2, 'ext_refs' => '{NETBOX}99'],
    ]]);

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(24, 'Butler')]]), $mercator, SiteSyncHandler::class, perimeterId: 1);

    expect($stats)->toMatchArray(['created' => 1, 'updated' => 0, 'deleted' => 0, 'marked_old' => 0])
        ->and($mercator->data['sites'][1]['ext_refs'])->toBeNull()
        ->and($mercator->data['sites'])->toHaveKey(2);
});

it('compte une erreur Mercator sur un objet, la journalise et continue avec les suivants', function () {
    $logs = captureLogs();
    $mercator = new FakeMercatorClient;
    $mercator->rejectNames = ['R1'];

    $stats = runSync(new FakeNetboxClient(['dcim/sites' => [nbSite(1, 'R1'), nbSite(2, 'Lyon')]]), $mercator, SiteSyncHandler::class);

    expect($stats)->toMatchArray(['created' => 1, 'errors' => 1])
        ->and(array_keys($mercator->byName('sites')))->toBe(['Lyon'])
        ->and($logs->firstWhere('level', 'error')->message)->toBe('[sites] Erreur sur R1 (#1) : Erreur Mercator 422 sur sites : The name field must be at least 3 characters.');
});

it('signale un endpoint Mercator absent sans échouer', function () {
    $stats = runSync(new FakeNetboxClient, new FakeMercatorClient(missing: ['bays']), RackSyncHandler::class);

    expect($stats['endpoint_missing'])->toBeTrue();
});
