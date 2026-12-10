<?php

namespace App\Services\Netbox\Links;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Concerns\FiltersMercatorPerimeter;
use App\Services\Netbox\Concerns\ReadsNetboxExtRefs;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\Handlers\Devices\PhysicalServerSyncHandler;
use App\Services\Netbox\Links\Concerns\MergesNetboxRelations;
use App\Services\Netbox\SyncFilters;
use Illuminate\Support\Facades\Log;

/**
 * Liens cluster ↔ serveurs physiques membres : un device NetBox rattaché à un cluster
 * (champ cluster du device, hôte de virtualisation) est lié à ce cluster dans Mercator.
 *
 * La relation est écrite côté serveur physique (PUT physical-servers/{id} avec
 * clusters) : la fiche d'un cluster Mercator n'expose pas ses serveurs, la fiche d'un
 * serveur expose ses clusters. Pour chaque serveur physique tagué {NETBOX}<id> dont le
 * device est lu dans NetBox (mêmes filtres que physical_servers), les liens vers des
 * clusters tagués {NETBOX} sont remplacés par le cluster NetBox du device ; les autres
 * sont conservés.
 */
class ClusterLinkSyncService
{
    use FiltersMercatorPerimeter;
    use MergesNetboxRelations;
    use ReadsNetboxExtRefs;

    public function __construct(private readonly PhysicalServerSyncHandler $servers) {}

    /**
     * @return array{updated: int, unchanged: int, skipped: int, errors: int}
     */
    public function sync(
        NetboxClientInterface $netbox,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
        ?SyncFilters $filters = null,
    ): array {
        $stats = ['updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0];
        $filters ??= new SyncFilters;

        // Mêmes paramètres que les types de devices : collection déjà en cache.
        $devices = $netbox->getAll($this->servers->netboxEndpoint(), $this->servers->netboxQueryParams() + $this->servers->netboxScopeParams($filters));

        $physical = $this->indexByNetboxId($this->onlyPerimeter($mercator->getAll('physical-servers'), $perimeterId));
        $clusters = $this->indexByNetboxId($this->onlyPerimeter($mercator->getAll('clusters'), $perimeterId));
        $managedClusters = $this->managedIds($clusters);

        foreach ($devices as $device) {
            $record = $physical[(string) $device['id']] ?? null;

            if ($record === null) {
                // Device non routé vers physical_servers, exclu ou hors périmètre Mercator.
                continue;
            }

            $desired = [];
            if (isset($device['cluster']['id'])) {
                $cluster = $clusters[(string) $device['cluster']['id']] ?? null;
                $cluster !== null
                    ? $desired[] = (int) $cluster['id']
                    : Log::debug("[cluster-links] {$record['name']} : cluster NetBox « ".($device['cluster']['name'] ?? $device['cluster']['id']).' » absent de Mercator — lien ignoré');
            }

            $this->mergeRelations($mercator, 'physical-servers', 'cluster-links', $record, [
                'clusters' => ['desired' => $desired, 'managed' => $managedClusters],
            ], $dryRun, $stats);
        }

        return $stats;
    }
}
