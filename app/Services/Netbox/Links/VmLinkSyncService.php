<?php

namespace App\Services\Netbox\Links;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Concerns\FiltersMercatorPerimeter;
use App\Services\Netbox\Concerns\ReadsNetboxExtRefs;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\Handlers\VirtualMachineSyncHandler;
use App\Services\Netbox\Links\Concerns\MergesNetboxRelations;
use App\Services\Netbox\SyncFilters;
use Illuminate\Support\Facades\Log;

/**
 * Liens serveur logique (VM NetBox) → serveur physique hôte (device) et cluster.
 *
 * Pour chaque serveur logique Mercator tagué {NETBOX}<id VM> dont la VM est lue dans
 * NetBox (mêmes filtres que le type logical_servers) :
 *  - physical_servers ← device hôte de la VM (serveur physique tagué {NETBOX}<id>) ;
 *  - clusters         ← cluster de la VM (cluster tagué {NETBOX}<id>).
 * Les liens vers des objets non tagués {NETBOX} sont conservés (cf. MergesNetboxRelations).
 * Un serveur logique hors des filtres de périmètre n'est pas touché.
 */
class VmLinkSyncService
{
    use FiltersMercatorPerimeter;
    use MergesNetboxRelations;
    use ReadsNetboxExtRefs;

    public function __construct(private readonly VirtualMachineSyncHandler $vms) {}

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

        // Mêmes paramètres que le type logical_servers : collection déjà en cache.
        $vms = $netbox->getAll($this->vms->netboxEndpoint(), $this->vms->netboxQueryParams() + $this->vms->netboxScopeParams($filters));

        $logical = $this->indexByNetboxId($this->onlyPerimeter($mercator->getAll('logical-servers'), $perimeterId));
        $servers = $this->indexByNetboxId($this->onlyPerimeter($mercator->getAll('physical-servers'), $perimeterId));
        $clusters = $this->indexByNetboxId($this->onlyPerimeter($mercator->getAll('clusters'), $perimeterId));
        $managedServers = $this->managedIds($servers);
        $managedClusters = $this->managedIds($clusters);

        foreach ($vms as $vm) {
            $record = $logical[(string) $vm['id']] ?? null;

            if ($record === null) {
                // VM exclue (statut), pas encore créée (dry-run) ou hors périmètre Mercator.
                $stats['skipped']++;

                continue;
            }

            $desiredServers = [];
            if (isset($vm['device']['id'])) {
                $host = $servers[(string) $vm['device']['id']] ?? null;
                $host !== null
                    ? $desiredServers[] = (int) $host['id']
                    : Log::debug("[vm-links] {$record['name']} : hôte NetBox « ".($vm['device']['name'] ?? $vm['device']['id']).' » absent des serveurs physiques Mercator (rôle non routé vers physical_servers ?) — lien ignoré');
            }

            $desiredClusters = [];
            if (isset($vm['cluster']['id'])) {
                $cluster = $clusters[(string) $vm['cluster']['id']] ?? null;
                $cluster !== null
                    ? $desiredClusters[] = (int) $cluster['id']
                    : Log::debug("[vm-links] {$record['name']} : cluster NetBox « ".($vm['cluster']['name'] ?? $vm['cluster']['id']).' » absent de Mercator — lien ignoré');
            }

            $this->mergeRelations($mercator, 'logical-servers', 'vm-links', $record, [
                'physical_servers' => ['desired' => $desiredServers, 'managed' => $managedServers],
                'clusters' => ['desired' => $desiredClusters, 'managed' => $managedClusters],
            ], $dryRun, $stats);
        }

        return $stats;
    }
}
