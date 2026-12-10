<?php

use App\Services\Netbox\Mappers\LocationMapper;
use App\Services\Netbox\Mappers\RackMapper;
use App\Services\Netbox\Mappers\SiteMapper;

function locationRefs(array $overrides = []): array
{
    return ['refs' => array_replace_recursive([
        'sites' => ['by_tag' => [], 'by_name' => []],
        'buildings' => ['by_tag' => [], 'by_name' => []],
        'bays' => ['by_tag' => []],
    ], $overrides)];
}

// ── Sites ────────────────────────────────────────────────────────────────────

it('mappe un site NetBox : nom et champs sans équivalent dans la description', function () {
    $site = netboxFixture('netbox_sites_page1')['results'][0]; // Butler Communications

    $payload = (new SiteMapper)->map($site, []);

    expect($payload)->toHaveKeys(['name', 'description'])
        ->and($payload['name'])->toBe('Butler Communications')
        ->and($payload['description'])
        ->toContain('"status" : "Active"')
        ->toContain('"region" : "North Carolina"')
        ->toContain('"tenant" : "NC State University"')
        ->toContain('"facility" : "BUT"')
        ->toContain('"physical_address" : "3210 Faucette Dr., Raleigh, NC 27607"')
        ->toContain('"tags" : "Golf, Lima, X-ray"')
        ->not->toContain('"id"')
        ->not->toContain('_count')
        ->not->toContain('"url"')
        ->not->toContain('"created"');
});

it('place description et commentaires NetBox en tête de la description', function () {
    $payload = (new SiteMapper)->map([
        'id' => 1, 'name' => 'Paris', 'description' => 'Siège', 'comments' => 'Accès badge',
        'custom_fields' => ['code_insee' => '75056', 'vide' => null], 'latitude' => null,
    ], []);

    expect($payload['description'])->toBe('Siège<br>Accès badge<br>"code_insee" : "75056"');
});

it('renvoie une description nulle quand il n\'y a rien à reporter', function () {
    expect((new SiteMapper)->map(['id' => 1, 'name' => 'Paris', 'tags' => []], [])['description'])->toBeNull();
});

it('échappe le HTML des valeurs NetBox reportées', function () {
    $payload = (new SiteMapper)->map(['id' => 1, 'name' => 'X', 'facility' => '<script>'], []);

    expect($payload['description'])->toBe('"facility" : "&lt;script&gt;"');
});

// ── Locations ────────────────────────────────────────────────────────────────

it('rattache une location à son site Mercator par tag', function () {
    $location = netboxFixture('netbox_locations')[0]; // Row 1, site MDF (#21)

    $payload = (new LocationMapper)->map($location, locationRefs(['sites' => ['by_tag' => ['21' => 7]]]));

    expect($payload)->toMatchArray(['name' => 'Row 1', 'site_id' => 7, 'building_id' => null])
        ->and($payload['description'])->toContain('"status" : "Active"')->not->toContain('"site"');
});

it('rattache une location à son site par nom quand le site n\'est pas encore tagué', function () {
    $location = netboxFixture('netbox_locations')[0];

    $payload = (new LocationMapper)->map($location, locationRefs(['sites' => ['by_name' => ['mdf' => 3]]]));

    expect($payload['site_id'])->toBe(3);
});

it('rattache une location enfant au bâtiment de sa location parente', function () {
    $child = ['id' => 9, 'name' => 'Salle 1', 'site' => ['id' => 21, 'name' => 'MDF'], 'parent' => ['id' => 1, 'name' => 'Row 1']];

    $payload = (new LocationMapper)->map($child, locationRefs([
        'sites' => ['by_tag' => ['21' => 7]],
        'buildings' => ['by_tag' => ['1' => ['id' => 40, 'site_id' => 7]]],
    ]));

    expect($payload)->toMatchArray(['site_id' => 7, 'building_id' => 40])
        ->and($payload['description'])->toBeNull();
});

it('ne résout un bâtiment parent par nom que dans le même site', function () {
    $child = ['id' => 9, 'name' => 'Salle 1', 'site' => ['id' => 21, 'name' => 'MDF'], 'parent' => ['id' => 1, 'name' => 'Row 1']];
    $byName = ['row 1' => [['id' => 50, 'site_id' => 99], ['id' => 51, 'site_id' => 7]]];

    $payload = (new LocationMapper)->map($child, locationRefs([
        'sites' => ['by_tag' => ['21' => 7]],
        'buildings' => ['by_name' => $byName],
    ]));

    expect($payload['building_id'])->toBe(51);
});

it('laisse une référence introuvable vide avec un seul warning par référence', function () {
    $logs = captureLogs();
    $mapper = new LocationMapper;
    $location = netboxFixture('netbox_locations')[0];

    $mapper->map($location, locationRefs());
    $mapper->map($location, locationRefs());

    $warnings = $logs->where('level', 'warning')->pluck('message');
    expect($warnings)->toHaveCount(1)
        ->and($warnings->first())->toContain('site NetBox « MDF » (#21) introuvable dans Mercator — référence laissée vide (synchronisez d\'abord le type sites)');
});

// ── Racks ────────────────────────────────────────────────────────────────────

it('mappe un rack : type = rôle, site et bâtiment résolus', function () {
    $rack = collect(netboxFixture('netbox_racks'))->firstWhere('name', 'R101'); // Row 1, rôle Infrastructure

    $payload = (new RackMapper)->map($rack, locationRefs([
        'sites' => ['by_tag' => ['21' => 7]],
        'buildings' => ['by_tag' => ['1' => ['id' => 40, 'site_id' => 7]]],
    ]));

    expect($payload)->toMatchArray(['name' => 'R101', 'type' => 'Infrastructure', 'site_id' => 7, 'building_id' => 40])
        ->and($payload['description'])->toContain('"form_factor" : "4-post cabinet"')
        ->not->toContain('"role"')->not->toContain('"location"');
});

it('prend le format du rack comme type à défaut de rôle et de modèle', function () {
    $rack = netboxFixture('netbox_racks')[0]; // Comms closet, sans rôle ni rack_type

    $payload = (new RackMapper)->map($rack, locationRefs());

    expect($payload['type'])->toBe('Wall-mounted cabinet')
        ->and($payload['building_id'])->toBeNull()
        ->and($payload['description'])->not->toContain('form_factor');
});

it('prend le modèle de rack (rack_type) comme type à défaut de rôle', function () {
    $payload = (new RackMapper)->map(['id' => 1, 'name' => 'R1', 'role' => null, 'rack_type' => ['id' => 2, 'model' => 'APC AR3100', 'display' => 'APC AR3100']], locationRefs());

    expect($payload['type'])->toBe('APC AR3100');
});

it('n\'accepte pas un bâtiment d\'un autre site pour un rack', function () {
    $rack = collect(netboxFixture('netbox_racks'))->firstWhere('name', 'R101');

    $payload = (new RackMapper)->map($rack, locationRefs([
        'sites' => ['by_tag' => ['21' => 7]],
        'buildings' => ['by_name' => ['row 1' => [['id' => 50, 'site_id' => 99]]]],
    ]));

    expect($payload['building_id'])->toBeNull();
});
