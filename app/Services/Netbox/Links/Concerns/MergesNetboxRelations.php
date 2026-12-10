<?php

namespace App\Services\Netbox\Links\Concerns;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mise à jour d'une relation Mercator (liste d'identifiants envoyée dans un PUT, que
 * l'API remplace en bloc) sans écraser les liens des autres sources.
 *
 * Le connecteur ne « possède » que les liens vers des objets Mercator tagués {NETBOX} :
 * ceux-là sont remplacés par l'état NetBox. Les liens vers des objets créés à la main ou
 * par une autre source (GLPI…) sont conservés. L'objet n'est réécrit que si une de ses
 * relations change.
 */
trait MergesNetboxRelations
{
    /**
     * @param  array  $record  objet Mercator (collection) : id, name
     * @param  array<string, array{desired: array<int, int>, managed: array<int, true>}>  $relations
     *                                                                                                relation → identifiants voulus (NetBox) et identifiants possédés par le connecteur
     * @param  array{updated: int, unchanged: int, skipped: int, errors: int}  $stats
     */
    protected function mergeRelations(
        MercatorClientInterface $mercator,
        string $endpoint,
        string $logPrefix,
        array $record,
        array $relations,
        bool $dryRun,
        array &$stats,
    ): void {
        try {
            $current = $mercator->get($endpoint, (int) $record['id']);
            $payload = [];
            $changes = [];

            foreach ($relations as $relation => ['desired' => $desired, 'managed' => $managed]) {
                $existing = array_map('intval', (array) ($current[$relation] ?? []));
                $kept = array_values(array_filter($existing, fn ($id) => ! isset($managed[$id])));
                $merged = array_values(array_unique([...$kept, ...array_map('intval', $desired)]));
                sort($merged);
                $sortedExisting = $existing;
                sort($sortedExisting);

                if ($merged !== $sortedExisting) {
                    $payload[$relation] = $merged;
                    $changes[] = "{$relation} [".implode(', ', $sortedExisting).'] → ['.implode(', ', $merged).']';
                }
            }

            if ($payload === []) {
                $stats['unchanged']++;

                return;
            }

            if (! $dryRun) {
                // name est exigé par la validation Mercator d'une mise à jour.
                $mercator->update($endpoint, (int) $record['id'], ['name' => $record['name']] + $payload);
            }

            $stats['updated']++;
            Log::info("[{$logPrefix}] {$record['name']} : ".implode(' ; ', $changes));
        } catch (Throwable $e) {
            $stats['errors']++;
            Log::error("[{$logPrefix}] Erreur sur {$record['name']} : ".$e->getMessage());
        }
    }

    /**
     * @return array<int, true> identifiants Mercator des objets tagués {NETBOX}
     */
    protected function managedIds(array $indexByNetboxId): array
    {
        return array_fill_keys(array_map(fn ($item) => (int) $item['id'], array_values($indexByNetboxId)), true);
    }
}
