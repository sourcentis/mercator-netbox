<?php

namespace Tests\Support;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use RuntimeException;

/**
 * Mercator en mémoire pour les tests de NetboxSyncService. Reproduit les règles de
 * l'API utiles au connecteur : nom unique par périmètre (HTTP 422), mise à jour
 * partielle, endpoint inconnu (HTTP 404). Journalise chaque écriture.
 */
class FakeMercatorClient implements MercatorClientInterface
{
    /** @var array<string, array<int, array>> endpoint → id → objet */
    public array $data = [];

    /** @var array<int, array{0: string, 1: string, 2: int|null, 3: array}> [verbe, endpoint, id, payload] */
    public array $writes = [];

    /** @var array<int, string> noms refusés par validation (ex. trop courts : HTTP 422) */
    public array $rejectNames = [];

    private int $nextId = 1000;

    /**
     * @param  array<string, array<int, array>>  $data  endpoint → liste d'objets (avec id)
     * @param  array<int, string>  $missing  endpoints répondant 404
     */
    public function __construct(array $data = [], private readonly array $missing = [])
    {
        foreach ($data as $endpoint => $items) {
            $this->data[$endpoint] = [];
            foreach ($items as $item) {
                $this->data[$endpoint][$item['id']] = $item + ['perimeter_id' => null, 'ext_refs' => null];
            }
        }
    }

    public function authenticate(): void {}

    public function getBuildings(): array
    {
        return $this->getAll('buildings');
    }

    public function getSites(): array
    {
        return $this->getAll('sites');
    }

    public function getAll(string $endpoint): array
    {
        if (in_array($endpoint, $this->missing, true)) {
            throw new RuntimeException("Erreur lors de la récupération de {$endpoint} : 404");
        }

        return array_values($this->data[$endpoint] ?? []);
    }

    /** @var array<string, array<int, array<string, array<int, int>>>> endpoint → id → relation → ids */
    public array $relations = [];

    public function get(string $endpoint, int $id): array
    {
        if (! isset($this->data[$endpoint][$id])) {
            throw new RuntimeException("Erreur lors de la lecture de {$endpoint}/{$id} : 404");
        }

        return $this->data[$endpoint][$id] + ($this->relations[$endpoint][$id] ?? []);
    }

    public function create(string $endpoint, array $payload): array
    {
        $this->assertNameAvailable($endpoint, $payload, null);
        $id = $this->nextId++;
        $this->data[$endpoint][$id] = ['id' => $id] + $payload + ['perimeter_id' => null, 'ext_refs' => null];
        $this->writes[] = ['create', $endpoint, $id, $payload];

        return $this->data[$endpoint][$id];
    }

    public function update(string $endpoint, int $id, array $payload): array
    {
        $this->assertNameAvailable($endpoint, $payload + $this->data[$endpoint][$id], $id);
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $this->relations[$endpoint][$id][$key] = array_values($value);
                unset($payload[$key]);
            }
        }
        $this->data[$endpoint][$id] = $payload + $this->data[$endpoint][$id];
        $this->writes[] = ['update', $endpoint, $id, $payload];

        return [];
    }

    public function delete(string $endpoint, int $id): void
    {
        unset($this->data[$endpoint][$id]);
        $this->writes[] = ['delete', $endpoint, $id, []];
    }

    public function perimeterExists(int $id): ?bool
    {
        return true;
    }

    /** Objets d'un endpoint indexés par nom. */
    public function byName(string $endpoint): array
    {
        return array_column(array_values($this->data[$endpoint] ?? []), null, 'name');
    }

    private function assertNameAvailable(string $endpoint, array $item, ?int $id): void
    {
        // Objets sans nom (liens physiques) : pas de contrainte d'unicité.
        if (! array_key_exists('name', $item)) {
            return;
        }

        if (in_array($item['name'], $this->rejectNames, true)) {
            throw new RuntimeException("Erreur Mercator 422 sur {$endpoint} : The name field must be at least 3 characters.");
        }

        foreach ($this->data[$endpoint] ?? [] as $other) {
            if ($other['id'] !== $id
                && mb_strtolower((string) $other['name']) === mb_strtolower((string) $item['name'])
                && ($other['perimeter_id'] ?? null) === ($item['perimeter_id'] ?? null)) {
                throw new RuntimeException("Erreur Mercator 422 sur {$endpoint} : The name has already been taken.");
            }
        }
    }
}
