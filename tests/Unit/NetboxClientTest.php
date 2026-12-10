<?php

use App\Services\Netbox\NetboxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// ── Client REST NetBox : authentification, pagination, filtres, erreurs ──────

const NB_V2_TOKEN = 'nbt_LADUcwO22erX.JVBwCnq7iTwE337xX7o8jXxWcWInAGY2ODby5SUq';
const NB_V1_TOKEN = '0123456789abcdef0123456789abcdef01234567';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
});

function netboxClient(array $config = []): NetboxClient
{
    return new NetboxClient($config + [
        'url' => 'https://netbox.test',
        'token' => NB_V2_TOKEN,
        'token_type' => null,
        'verify_ssl' => true,
        'timeout' => 30,
        'page_size' => 1000,
        'retries' => 3,
    ]);
}

/**
 * Page NetBox synthétique : $count items à partir de l'id $from.
 */
function netboxPage(int $from, int $count, int $total, ?string $next): array
{
    return [
        'count' => $total,
        'next' => $next,
        'previous' => null,
        'results' => array_map(fn ($i) => ['id' => $i, 'name' => "item-{$i}"], range($from, $from + $count - 1)),
    ];
}

// ── Authentification ─────────────────────────────────────────────────────────

it('envoie un jeton v2 (nbt_) en Bearer', function () {
    Http::fake(['netbox.test/api/status/' => Http::response(netboxFixture('netbox_status'))]);

    netboxClient()->status();

    Http::assertSent(fn (Request $r) => $r->header('Authorization') === ['Bearer '.NB_V2_TOKEN]
        && $r->header('Accept') === ['application/json']);
});

it('envoie un jeton v1 (legacy) avec le schéma Token', function () {
    Http::fake(['netbox.test/api/status/' => Http::response(netboxFixture('netbox_status'))]);

    netboxClient(['token' => NB_V1_TOKEN])->status();

    Http::assertSent(fn (Request $r) => $r->header('Authorization') === ['Token '.NB_V1_TOKEN]);
});

it('respecte NETBOX_TOKEN_TYPE qui force le schéma', function (string $type, string $expected) {
    Http::fake(['netbox.test/api/status/' => Http::response(netboxFixture('netbox_status'))]);

    netboxClient(['token_type' => $type])->status();

    Http::assertSent(fn (Request $r) => $r->header('Authorization') === ["{$expected} ".NB_V2_TOKEN]);
})->with([
    'token' => ['token', 'Token'],
    'Bearer (casse ignorée)' => ['Bearer', 'Bearer'],
]);

it('refuse un NETBOX_TOKEN_TYPE invalide', function () {
    netboxClient(['token_type' => 'basic'])->status();
})->throws(RuntimeException::class, 'NETBOX_TOKEN_TYPE invalide');

it('échoue clairement sans jeton ni URL', function (array $config, string $message) {
    expect(fn () => netboxClient($config)->status())->toThrow(RuntimeException::class, $message);
})->with([
    'jeton absent' => [['token' => ''], 'NETBOX_TOKEN non configuré'],
    'URL absente' => [['url' => null], 'NETBOX_URL non configurée'],
]);

// ── /api/status/ ─────────────────────────────────────────────────────────────

it('renvoie l\'état de NetBox (version)', function () {
    Http::fake(['netbox.test/api/status/' => Http::response(netboxFixture('netbox_status'))]);

    expect(netboxClient()->status()['netbox-version'])->toBe('4.7.6');
});

it('tolère une NETBOX_URL saisie avec le suffixe /api', function () {
    Http::fake(['netbox.test/api/status/' => Http::response(netboxFixture('netbox_status'))]);

    netboxClient(['url' => 'https://netbox.test/api/'])->status();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://netbox.test/api/status/');
});

it('détecte une URL qui ne pointe pas vers NetBox', function (mixed $body, string $message) {
    Http::fake(['netbox.test/api/status/' => Http::response($body)]);

    expect(fn () => netboxClient()->status())->toThrow(RuntimeException::class, $message);
})->with([
    'page HTML' => ['<html><body>Login</body></html>', 'Réponse non JSON'],
    'autre API JSON' => [['status' => 'ok'], 'ce n\'est pas une API NetBox'],
]);

// ── Pagination ───────────────────────────────────────────────────────────────

it('suit « next » jusqu\'à la fin de la collection (réponses NetBox réelles)', function () {
    Http::fake([
        'netbox.test/api/dcim/sites/?limit=20&offset=0' => Http::response(netboxFixture('netbox_sites_page1')),
        'netbox.test/api/dcim/sites/?limit=20&offset=20' => Http::response(netboxFixture('netbox_sites_page2')),
    ]);

    $sites = netboxClient(['page_size' => 20])->getAll('dcim/sites');

    expect($sites)->toHaveCount(24)
        ->and(array_column($sites, 'id'))->toBe(array_values(array_unique(array_column($sites, 'id'))))
        ->and($sites[0])->toHaveKeys(['id', 'name', 'slug', 'status', 'region', 'tenant']);
    Http::assertSentCount(2);
});

it('reprend la query string de « next » sur l\'URL configurée (hôte annoncé ignoré)', function () {
    // Les fixtures réelles annoncent "next": "http://localhost:8001/api/…" : derrière un
    // reverse proxy, cet hôte peut être injoignable depuis le connecteur.
    Http::fake([
        'netbox.test/api/dcim/sites/*' => Http::sequence()
            ->push(netboxFixture('netbox_sites_page1'))
            ->push(netboxFixture('netbox_sites_page2')),
    ]);

    netboxClient(['page_size' => 20])->getAll('dcim/sites');

    $urls = [];
    Http::assertSent(function (Request $r) use (&$urls) {
        $urls[] = $r->url();

        return true;
    });
    expect($urls)->toBe([
        'https://netbox.test/api/dcim/sites/?limit=20&offset=0',
        'https://netbox.test/api/dcim/sites/?limit=20&offset=20',
    ]);
});

it('ne tronque pas une collection de plus de 1000 objets', function () {
    Http::fake([
        'netbox.test/api/ipam/prefixes/*' => Http::sequence()
            ->push(netboxPage(1, 1000, 2500, 'http://x/api/ipam/prefixes/?limit=1000&offset=1000'))
            ->push(netboxPage(1001, 1000, 2500, 'http://x/api/ipam/prefixes/?limit=1000&offset=2000'))
            ->push(netboxPage(2001, 500, 2500, null)),
    ]);

    $items = netboxClient()->getAll('ipam/prefixes');

    expect($items)->toHaveCount(2500)
        ->and($items[2499]['id'])->toBe(2500);
    Http::assertSentCount(3);
});

it('signale un écart entre le total annoncé et les objets lus', function () {
    $logs = captureLogs();
    Http::fake(['netbox.test/api/dcim/sites/*' => Http::response(netboxPage(1, 3, 4, null))]);

    expect(netboxClient()->getAll('dcim/sites'))->toHaveCount(3)
        ->and($logs->filter(fn ($l) => $l->level === 'warning')->first()?->message)
        ->toContain('3 item(s) lus pour un total annoncé de 4');
});

it('détecte une pagination qui ne progresse pas', function () {
    Http::fake([
        'netbox.test/api/dcim/sites/*' => Http::response(netboxPage(1, 2, 10, 'http://x/api/dcim/sites/?limit=1000&offset=0')),
    ]);

    netboxClient()->getAll('dcim/sites');
})->throws(RuntimeException::class, 'la page suivante est identique');

it('rejette une réponse de collection sans « results »', function () {
    Http::fake(['netbox.test/api/dcim/sites/*' => Http::response(['detail' => 'x'])]);

    netboxClient()->getAll('dcim/sites');
})->throws(RuntimeException::class, 'champ « results » absent');

// ── Filtres et paramètres ────────────────────────────────────────────────────

it('envoie les filtres en query string, une valeur multiple en paramètre répété', function () {
    Http::fake(['netbox.test/*' => Http::response(netboxPage(1, 1, 1, null))]);

    netboxClient(['page_size' => 500])->getAll('dcim/sites', [
        'status' => ['active', 'planned'],
        'tenant' => 'nms-ops',
        'tag' => ['prod'],
    ]);

    Http::assertSent(fn (Request $r) => $r->url()
        === 'https://netbox.test/api/dcim/sites/?limit=500&offset=0&status=active&status=planned&tenant=nms-ops&tag=prod');
});

it('omet config_context des devices et des VM, pas des autres endpoints', function (string $endpoint, bool $excluded) {
    Http::fake(['netbox.test/*' => Http::response(netboxPage(1, 1, 1, null))]);

    netboxClient()->getAll($endpoint);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'omit=config_context') === $excluded);
})->with([
    ['dcim/devices', true],
    ['virtualization/virtual-machines', true],
    ['dcim/sites', false],
    ['ipam/prefixes', false],
]);

it('ne recharge pas une collection déjà lue (mêmes paramètres, dans n\'importe quel ordre)', function () {
    Http::fake(['netbox.test/*' => Http::response(netboxPage(1, 2, 2, null))]);
    $client = netboxClient();

    $client->getAll('dcim/devices', ['status' => ['active', 'planned'], 'site' => 'dm-akron']);
    $client->getAll('dcim/devices/', ['site' => 'dm-akron', 'status' => ['planned', 'active']]);
    Http::assertSentCount(1);

    $client->getAll('dcim/devices', ['site' => 'dm-camden']);
    Http::assertSentCount(2);

    $client->flush();
    $client->getAll('dcim/devices', ['site' => 'dm-camden']);
    Http::assertSentCount(3);
});

// ── Lecture seule ────────────────────────────────────────────────────────────

it('n\'émet que des requêtes GET', function () {
    Http::fake([
        'netbox.test/api/status/' => Http::response(netboxFixture('netbox_status')),
        'netbox.test/api/dcim/sites/*' => Http::sequence()
            ->push(netboxFixture('netbox_sites_page1'))
            ->push(netboxFixture('netbox_sites_page2')),
    ]);

    $client = netboxClient(['page_size' => 20]);
    $client->status();
    $client->getAll('dcim/sites');

    Http::assertSentCount(3);
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});

it('ne journalise jamais le jeton', function () {
    $logs = captureLogs();
    Http::fake([
        'netbox.test/api/status/' => Http::response(netboxFixture('netbox_status')),
        'netbox.test/api/dcim/sites/*' => Http::sequence()
            ->push(['detail' => 'Invalid v2 token'], 403),
    ]);

    $client = netboxClient();
    $client->status();
    rescue(fn () => $client->getAll('dcim/sites'), report: false);

    expect($logs)->not->toBeEmpty();
    $logs->each(fn ($l) => expect($l->message.json_encode($l->context))
        ->not->toContain('JVBwCnq7iTwE337xX7o8jXxWcWInAGY2ODby5SUq')
        ->not->toContain('LADUcwO22erX'));
});

// ── Erreurs et nouvelles tentatives ──────────────────────────────────────────

it('explique un jeton refusé (NetBox répond 403 « Invalid v2 token »)', function () {
    Http::fake(['netbox.test/*' => Http::response(['detail' => 'Invalid v2 token'], 403)]);

    netboxClient()->status();
})->throws(RuntimeException::class, 'Jeton NetBox refusé (HTTP 403) — Invalid v2 token');

it('explique un jeton refusé en 401', function () {
    Http::fake(['netbox.test/*' => Http::response(['detail' => 'Authentication credentials were not provided.'], 401)]);

    netboxClient()->status();
})->throws(RuntimeException::class, 'Jeton NetBox refusé (HTTP 401)');

it('distingue un défaut de permission d\'un jeton invalide', function () {
    Http::fake(['netbox.test/*' => Http::response(['detail' => 'You do not have permission to perform this action.'], 403)]);

    netboxClient()->getAll('users/owners');
})->throws(RuntimeException::class, 'Accès NetBox refusé sur users/owners/ (HTTP 403)');

it('signale un endpoint absent (version de NetBox trop ancienne)', function () {
    Http::fake(['netbox.test/*' => Http::response('<h1>Not Found</h1>', 404)]);

    netboxClient()->getAll('users/owners');
})->throws(RuntimeException::class, 'Endpoint NetBox introuvable : users/owners/');

it('détaille une requête refusée (HTTP 400, ex. slug de site inconnu) sans retenter', function () {
    // Réponse réelle de NetBox 4.7.6 à ?site=inconnu
    Http::fake(['netbox.test/*' => Http::response(['site' => ['Select a valid choice. inconnu is not one of the available choices.']], 400)]);

    expect(fn () => netboxClient()->getAll('dcim/racks', ['site' => ['inconnu']]))
        ->toThrow(RuntimeException::class, 'Requête refusée par NetBox sur dcim/racks/ (HTTP 400) — site : Select a valid choice. inconnu is not one of the available choices. : vérifiez les filtres');

    Http::assertSentCount(1);
});

it('retente après un 429 en respectant Retry-After', function () {
    Http::fake([
        'netbox.test/*' => Http::sequence()
            ->push(['detail' => 'Request was throttled.'], 429, ['Retry-After' => '7'])
            ->push(netboxPage(1, 2, 2, null)),
    ]);

    expect(netboxClient()->getAll('dcim/sites'))->toHaveCount(2);
    Http::assertSentCount(2);
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 7000);
});

it('retente les erreurs 5xx avec un backoff exponentiel', function () {
    Http::fake([
        'netbox.test/*' => Http::sequence()
            ->push('Bad Gateway', 502)
            ->push('Service Unavailable', 503)
            ->push(netboxPage(1, 1, 1, null)),
    ]);

    expect(netboxClient()->getAll('dcim/sites'))->toHaveCount(1);
    Sleep::assertSequence([Sleep::for(500)->milliseconds(), Sleep::for(1000)->milliseconds()]);
});

it('retente une erreur réseau puis abandonne avec un message clair', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

    expect(fn () => netboxClient(['retries' => 2])->status())
        ->toThrow(RuntimeException::class, 'NetBox injoignable (https://netbox.test)');
    Sleep::assertSleptTimes(2);
});

it('abandonne après le nombre de tentatives configuré', function () {
    Http::fake(['netbox.test/*' => Http::response('Service Unavailable', 503)]);

    expect(fn () => netboxClient(['retries' => 2])->getAll('dcim/sites'))
        ->toThrow(RuntimeException::class, 'Erreur NetBox sur dcim/sites/ : HTTP 503');
    Http::assertSentCount(3);
});

it('borne le délai d\'attente, même avec un Retry-After excessif', function () {
    Http::fake([
        'netbox.test/*' => Http::sequence()
            ->push('', 429, ['Retry-After' => '3600'])
            ->push(netboxPage(1, 1, 1, null)),
    ]);

    netboxClient()->getAll('dcim/sites');

    Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 30_000);
});

it('applique le timeout et la vérification SSL configurés', function () {
    $client = netboxClient(['timeout' => 12, 'verify_ssl' => false]);
    $options = (fn () => $this->request())->call($client)->getOptions();

    expect($options['timeout'])->toBe(12)
        ->and($options['verify'])->toBeFalse();
});
