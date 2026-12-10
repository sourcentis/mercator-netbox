<?php

namespace App\Services\Netbox;

use App\Services\Netbox\Contracts\NetboxClientInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Client REST NetBox (≥ 4.5), en lecture seule : seules des requêtes GET sont émises.
 *
 * - Authentification par jeton : v2 "nbt_<clé>.<secret>" → "Authorization: Bearer …",
 *   v1 (legacy, 40 caractères hexadécimaux) → "Authorization: Token …". Détection
 *   automatique par le préfixe nbt_, surcharge par NETBOX_TOKEN_TYPE.
 * - Pagination limit/offset : on suit le champ "next" jusqu'à null, aucune collection
 *   n'est tronquée. Seule la query string de "next" est reprise (sur l'URL configurée),
 *   pour ne pas dépendre de l'hôte que NetBox croit servir derrière un reverse proxy.
 * - Retry exponentiel borné sur 429 (en respectant Retry-After), 5xx et erreurs réseau.
 * - Collections mémorisées pour la durée du run : les 9 types de devices partagent
 *   une seule requête dcim/devices.
 */
class NetboxClient implements NetboxClientInterface
{
    /**
     * Endpoints dont la représentation complète embarque le config_context rendu
     * (coûteux côté serveur, volumineux, inutile ici) : omis systématiquement via
     * ?omit=config_context (NetBox ignore silencieusement ?exclude=config_context,
     * vérifié sur NetBox 4.7.6).
     */
    private const OMIT_CONFIG_CONTEXT = ['dcim/devices', 'virtualization/virtual-machines'];

    /** Délai maximal entre deux tentatives (ms), y compris un Retry-After serveur. */
    private const MAX_BACKOFF_MS = 30_000;

    /** Garde-fou contre une pagination qui ne progresse pas. */
    private const MAX_PAGES = 10_000;

    /** @var array<string, list<array>> */
    private array $cache = [];

    public function __construct(private readonly array $config) {}

    // -------------------------------------------------------------------------
    // API publique
    // -------------------------------------------------------------------------

    public function status(): array
    {
        $json = $this->getJson('status/', []);

        if (! isset($json['netbox-version'])) {
            throw new RuntimeException(
                'Réponse inattendue de '.$this->apiUrl('status/').' : ce n\'est pas une API NetBox (vérifiez NETBOX_URL)'
            );
        }

        return $json;
    }

    public function getAll(string $endpoint, array $params = []): array
    {
        $endpoint = trim($endpoint, '/');

        if (in_array($endpoint, self::OMIT_CONFIG_CONTEXT, true)) {
            $params['omit'] ??= 'config_context';
        }

        $cacheKey = $endpoint.'?'.$this->buildQuery($this->sortParams($params));

        if (isset($this->cache[$cacheKey])) {
            Log::debug("[NetBox] {$endpoint} : collection déjà chargée (".count($this->cache[$cacheKey]).' item(s))');

            return $this->cache[$cacheKey];
        }

        $query = ['limit' => max(1, (int) ($this->config['page_size'] ?? 1000)), 'offset' => 0] + $params;
        $items = [];
        $expected = null;
        $pages = 0;
        $path = $endpoint.'/';
        $queryString = $this->buildQuery($query);

        while ($queryString !== null) {
            if (++$pages > self::MAX_PAGES) {
                throw new RuntimeException("Pagination NetBox anormale sur {$endpoint} (plus de ".self::MAX_PAGES.' pages)');
            }

            $json = $this->getJson($path, [], $queryString);

            if (! isset($json['results']) || ! is_array($json['results'])) {
                throw new RuntimeException("Réponse NetBox inattendue sur {$endpoint} : champ « results » absent");
            }

            array_push($items, ...$json['results']);
            $expected = isset($json['count']) ? (int) $json['count'] : $expected;

            Log::debug("[NetBox] {$endpoint} : page {$pages}, ".count($json['results']).' item(s), '.count($items).'/'.($expected ?? '?'));

            $next = $this->nextQueryString($json['next'] ?? null);

            if ($next !== null && $next === $queryString) {
                throw new RuntimeException("Pagination NetBox anormale sur {$endpoint} : la page suivante est identique à la page courante");
            }

            $queryString = $next;
        }

        if ($expected !== null && $expected !== count($items)) {
            // Objets créés ou supprimés dans NetBox pendant la lecture : le run reste
            // cohérent (chaque objet lu est valide), le suivant rattrapera l'écart.
            Log::warning("[NetBox] {$endpoint} : ".count($items)." item(s) lus pour un total annoncé de {$expected} (NetBox modifié pendant la lecture ?)");
        }

        Log::debug("[NetBox] {$endpoint} → ".count($items).' item(s) reçu(s)');

        return $this->cache[$cacheKey] = $items;
    }

    public function flush(): void
    {
        $this->cache = [];
    }

    // -------------------------------------------------------------------------
    // HTTP
    // -------------------------------------------------------------------------

    /**
     * GET avec gestion des erreurs et des nouvelles tentatives ; renvoie le JSON décodé.
     */
    private function getJson(string $path, array $params, ?string $queryString = null): array
    {
        $queryString ??= $this->buildQuery($params);
        $url = $this->apiUrl($path).($queryString !== '' ? '?'.$queryString : '');
        $retries = max(0, (int) ($this->config['retries'] ?? 3));

        for ($attempt = 0; ; $attempt++) {
            Log::debug("[NetBox] GET {$url}".($attempt > 0 ? " (tentative {$attempt}/{$retries})" : ''));

            try {
                $response = $this->request()->get($url);
            } catch (ConnectionException $e) {
                if ($attempt < $retries) {
                    $this->backoff($attempt, null, "erreur réseau : {$e->getMessage()}");

                    continue;
                }

                throw new RuntimeException("NetBox injoignable ({$this->baseUrl()}) : ".$e->getMessage(), 0, $e);
            }

            Log::debug("[NetBox] GET {$path} → HTTP {$response->status()}, ".strlen($response->body()).' octet(s)');

            if ($response->successful()) {
                $json = $response->json();

                if (! is_array($json)) {
                    throw new RuntimeException("Réponse non JSON de {$url} : vérifiez NETBOX_URL (URL racine de NetBox, sans /api)");
                }

                return $json;
            }

            if (($response->status() === 429 || $response->serverError()) && $attempt < $retries) {
                $this->backoff($attempt, $response, 'HTTP '.$response->status());

                continue;
            }

            throw $this->errorFor($response, $path);
        }
    }

    private function errorFor(Response $response, string $path): RuntimeException
    {
        $status = $response->status();
        $rawDetail = $response->json('detail');
        $detail = is_string($rawDetail) ? " — {$rawDetail}" : '';

        // NetBox répond 403 (et non 401) à un jeton invalide, expiré ou désactivé
        // ("Invalid v2 token", "Token expired"…) : distingué d'un défaut de permission.
        $tokenRejected = $status === 401
            || ($status === 403 && is_string($rawDetail) && stripos($rawDetail, 'token') !== false);

        Log::debug("[NetBox] Erreur GET {$path} : ".mb_substr($response->body(), 0, 500));

        return new RuntimeException(match (true) {
            $tokenRejected => "Jeton NetBox refusé (HTTP {$status}){$detail} : vérifiez NETBOX_TOKEN (jeton v2 complet « nbt_<clé>.<secret> »), son expiration et NETBOX_TOKEN_TYPE",
            $status === 403 => "Accès NetBox refusé sur {$path} (HTTP 403){$detail} : le jeton doit avoir la permission de lecture (view) sur cet objet",
            $status === 404 => "Endpoint NetBox introuvable : {$path} (HTTP 404) — version de NetBox trop ancienne ou NETBOX_URL incorrecte",
            $status === 429 => "NetBox limite le débit (HTTP 429) sur {$path} : nouvelles tentatives épuisées",
            $status === 400 => "Requête refusée par NetBox sur {$path} (HTTP 400)".$this->validationDetail($response).' : vérifiez les filtres (NETBOX_SITES, NETBOX_TENANTS, NETBOX_TAGS…)',
            default => "Erreur NetBox sur {$path} : HTTP {$status}{$detail}",
        });
    }

    /**
     * Erreurs de validation NetBox (HTTP 400) : {"site": ["Select a valid choice. x is
     * not one of the available choices."]} → " — site : Select a valid choice…".
     */
    private function validationDetail(Response $response): string
    {
        $errors = $response->json();

        if (! is_array($errors)) {
            return '';
        }

        $parts = [];
        foreach ($errors as $field => $messages) {
            $text = implode(' ', array_filter(array_map(fn ($m) => is_scalar($m) ? (string) $m : null, (array) $messages)));
            if ($text !== '') {
                $parts[] = is_string($field) ? "{$field} : {$text}" : $text;
            }
        }

        return $parts === [] ? '' : ' — '.implode(' ; ', $parts);
    }

    private function backoff(int $attempt, ?Response $response, string $reason): void
    {
        $delayMs = min(self::MAX_BACKOFF_MS, 500 * (2 ** $attempt));

        $retryAfter = $response?->header('Retry-After');
        if (is_string($retryAfter) && ctype_digit(trim($retryAfter))) {
            $delayMs = min(self::MAX_BACKOFF_MS, max($delayMs, (int) trim($retryAfter) * 1000));
        }

        Log::warning("[NetBox] {$reason} — nouvelle tentative dans {$delayMs} ms");

        Sleep::for($delayMs)->milliseconds();
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders([
            'Authorization' => $this->authorizationHeader(),
            'Accept' => 'application/json',
        ])
            ->withOptions(['verify' => (bool) ($this->config['verify_ssl'] ?? true)])
            ->timeout(max(1, (int) ($this->config['timeout'] ?? 30)));
    }

    private function authorizationHeader(): string
    {
        $token = trim((string) ($this->config['token'] ?? ''));

        if ($token === '') {
            throw new RuntimeException('NETBOX_TOKEN non configuré');
        }

        return $this->tokenScheme($token).' '.$token;
    }

    /**
     * "Bearer" pour un jeton v2 (préfixe nbt_), "Token" pour un jeton v1 legacy ;
     * NETBOX_TOKEN_TYPE=bearer|token force le schéma.
     */
    private function tokenScheme(string $token): string
    {
        $type = strtolower(trim((string) ($this->config['token_type'] ?? '')));

        return match ($type) {
            'bearer' => 'Bearer',
            'token' => 'Token',
            '' => str_starts_with($token, 'nbt_') ? 'Bearer' : 'Token',
            default => throw new RuntimeException("NETBOX_TOKEN_TYPE invalide : « {$type} » (valeurs acceptées : bearer, token, ou vide pour la détection automatique)"),
        };
    }

    // -------------------------------------------------------------------------
    // URL / query string
    // -------------------------------------------------------------------------

    private function baseUrl(): string
    {
        $url = rtrim((string) ($this->config['url'] ?? ''), '/');

        if ($url === '') {
            throw new RuntimeException('NETBOX_URL non configurée');
        }

        // Tolère une URL saisie avec le suffixe /api
        return preg_replace('#/api$#', '', $url);
    }

    private function apiUrl(string $path): string
    {
        return $this->baseUrl().'/api/'.ltrim($path, '/');
    }

    /**
     * Query string du lien "next" de NetBox (null en fin de collection).
     */
    private function nextQueryString(mixed $next): ?string
    {
        if (! is_string($next) || $next === '') {
            return null;
        }

        return parse_url($next, PHP_URL_QUERY) ?: null;
    }

    /**
     * Query string au format NetBox : une valeur tableau devient un paramètre répété
     * (status=active&status=planned), et non status[0]=… comme http_build_query().
     */
    private function buildQuery(array $params): string
    {
        $parts = [];

        foreach ($params as $key => $value) {
            foreach ((array) $value as $v) {
                if ($v === null) {
                    continue;
                }
                $parts[] = rawurlencode((string) $key).'='.rawurlencode(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
            }
        }

        return implode('&', $parts);
    }

    private function sortParams(array $params): array
    {
        ksort($params);

        return array_map(function ($v) {
            if (is_array($v)) {
                sort($v);
            }

            return $v;
        }, $params);
    }
}
