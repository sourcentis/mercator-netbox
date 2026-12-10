<?php

use App\Services\Mercator\MercatorClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// ── Client REST Mercator (repris de mercator-glpi) : lecture des collections ──

beforeEach(function () {
    Http::preventStrayRequests();
});

function mercatorClient(): MercatorClient
{
    Http::fake(['mercator.test/api/login' => Http::response(['access_token' => 'tok'])]);

    $client = new MercatorClient(['url' => 'https://mercator.test', 'login' => 'admin', 'password' => 'secret']);
    $client->authenticate();

    return $client;
}

it('lit une collection renvoyée en tableau JSON (format actuel de l\'API Mercator)', function () {
    $client = mercatorClient();
    Http::fake(['mercator.test/api/sites*' => Http::response([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']])]);

    expect($client->getAll('sites'))->toHaveCount(2);
    Http::assertSent(fn (Request $r) => $r->header('Authorization') === ['Bearer tok']);
});

it('suit links.next si l\'API venait à paginer (aucun objet perdu pour le nettoyage)', function () {
    $client = mercatorClient();
    Http::fake([
        'mercator.test/api/sites?per_page=1000' => Http::response([
            'data' => [['id' => 1, 'name' => 'A']],
            'links' => ['next' => 'https://mercator.test/api/sites?per_page=1000&page=2'],
            'meta' => ['current_page' => 1, 'last_page' => 2],
        ]),
        'mercator.test/api/sites?per_page=1000&page=2' => Http::response([
            'data' => [['id' => 2, 'name' => 'B']],
            'links' => ['next' => null],
            'meta' => ['current_page' => 2, 'last_page' => 2],
        ]),
    ]);

    expect(array_column($client->getAll('sites'), 'id'))->toBe([1, 2]);
});

it('échoue si une page suivante est en erreur', function () {
    $client = mercatorClient();
    Http::fake([
        'mercator.test/api/sites?per_page=1000' => Http::response([
            'data' => [['id' => 1]],
            'links' => ['next' => 'https://mercator.test/api/sites?page=2'],
        ]),
        'mercator.test/api/sites?page=2' => Http::response('boom', 500),
    ]);

    $client->getAll('sites');
})->throws(RuntimeException::class, 'Erreur lors de la récupération de sites (page 2) : 500');

it('lit la fiche d\'un objet avec ses relations (format réel : JsonResource « data »)', function () {
    $client = mercatorClient();
    Http::fake(['mercator.test/api/logical-servers/30' => Http::response(['data' => ['id' => 30, 'name' => 'vm1', 'physical_servers' => [10], 'clusters' => [20, 22]]])]);

    expect($client->get('logical-servers', 30))->toMatchArray(['id' => 30, 'physical_servers' => [10], 'clusters' => [20, 22]]);
});

it('signale une fiche illisible', function () {
    $client = mercatorClient();
    Http::fake(['mercator.test/api/logical-servers/99' => Http::response(['message' => 'Not found'], 404)]);

    $client->get('logical-servers', 99);
})->throws(RuntimeException::class, 'Erreur lors de la lecture de logical-servers/99 : 404');
