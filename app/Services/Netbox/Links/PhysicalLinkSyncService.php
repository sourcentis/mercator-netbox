<?php

namespace App\Services\Netbox\Links;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Concerns\AppliesOwnership;
use App\Services\Netbox\Concerns\ComparesMercatorValues;
use App\Services\Netbox\Concerns\FiltersMercatorPerimeter;
use App\Services\Netbox\Concerns\ReadsNetboxExtRefs;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\Mappers\CableMapper;
use App\Services\Netbox\SyncFilters;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Câbles NetBox (dcim/cables) → liens physiques Mercator (physical-links).
 *
 * Un lien physique Mercator n'a pas de nom : la réconciliation se fait par tag
 * uniquement. Chaque paire de terminaisons d'un câble devient un lien : la paire n°1
 * porte {NETBOX}<id du câble>, les suivantes (câble breakout) {NETBOX-CABLE-<n>}<id>.
 * Les extrémités sont résolues sur les devices déjà synchronisés (tag {NETBOX}<id du
 * device>, quel que soit l'endpoint où le device est routé).
 *
 * tenant / owner du câble → owner_id / responsible_id (cf. AppliesOwnership).
 *
 * Câbles ignorés (comptés) : extrémité de circuit ou d'arrivée électrique, câble
 * d'alimentation sans NETBOX_SYNC_POWER_CABLES, nombre de terminaisons différent de
 * part et d'autre, extrémité sur un device absent de Mercator. Un lien Mercator tagué
 * dont le câble n'est plus synchronisable est orphelin ; un lien non tagué n'est jamais
 * touché.
 */
class PhysicalLinkSyncService
{
    use AppliesOwnership;
    use ComparesMercatorValues;
    use FiltersMercatorPerimeter;
    use ReadsNetboxExtRefs;

    public const ENDPOINT = 'physical-links';

    /** Endpoint Mercator d'un device → préfixe des champs d'extrémité. */
    public const DEVICE_ENDPOINTS = [
        'physical-switches' => 'physical_switch',
        'physical-routers' => 'physical_router',
        'physical-security-devices' => 'physical_security_device',
        'physical-servers' => 'physical_server',
        'storage-devices' => 'storage_device',
        'wifi-terminals' => 'wifi_terminal',
        'peripherals' => 'peripheral',
        'phones' => 'phone',
        'workstations' => 'workstation',
    ];

    /** Terminaisons de câbles réseau et console, portées par un device. */
    private const NETWORK_TERMINATIONS = ['dcim.interface', 'dcim.frontport', 'dcim.rearport', 'dcim.consoleport', 'dcim.consoleserverport'];

    /** Terminaisons de câbles d'alimentation portées par un device (opt-in). */
    private const POWER_TERMINATIONS = ['dcim.powerport', 'dcim.poweroutlet'];

    public function __construct(private readonly CableMapper $mapper) {}

    /**
     * @return array{created: int, updated: int, unchanged: int, deleted: int, marked_old: int, skipped: int, errors: int}
     */
    public function sync(
        NetboxClientInterface $netbox,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
        ?SyncFilters $filters = null,
    ): array {
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'marked_old' => 0, 'skipped' => 0, 'errors' => 0];
        $filters ??= new SyncFilters;
        $skipReasons = [];

        // ── 1. Câbles NetBox ──────────────────────────────────────────────────

        $scope = array_filter(['site' => $filters->sites, 'tenant' => $filters->tenants, 'tag' => $filters->tags]);
        $statuses = array_map(fn ($s) => mb_strtolower(trim((string) $s)), (array) config('netbox.allowed_statuses.cables', []));
        $cables = $this->withStatus($netbox->getAll('dcim/cables', $scope), $statuses);

        // Câbles existants mais hors des filtres de périmètre : leurs liens sont conservés.
        $outOfScope = [];
        if ($scope !== []) {
            $inScope = array_fill_keys(array_map(fn ($c) => (string) $c['id'], $cables), true);
            foreach ($this->withStatus($netbox->getAll('dcim/cables', ['fields' => 'id,status']), $statuses) as $cable) {
                if (! isset($inScope[(string) $cable['id']])) {
                    $outOfScope[(string) $cable['id']] = true;
                }
            }
        }

        // ── 2. Mercator : devices (extrémités) et liens existants ────────────

        $devices = $this->deviceIndex($mercator, $perimeterId);

        try {
            $existingLinks = $this->onlyPerimeter($mercator->getAll(self::ENDPOINT), $perimeterId);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), ': 404')) {
                Log::warning('[physical-links] Endpoint non disponible dans Mercator (404) — synchronisation ignorée');

                return $stats;
            }
            throw $e;
        }

        $entities = $this->entityIndex($this->onlyPerimeter($mercator->getAll('entities'), $perimeterId));
        $ownershipSupported = $this->ownershipSupported($existingLinks);

        $byKey = [];
        foreach ($existingLinks as $link) {
            if (($key = $this->linkKey($link['ext_refs'] ?? null)) !== null) {
                $byKey[$key] = $link;
            }
        }

        // ── 3. Câble → liens ──────────────────────────────────────────────────

        $seen = [];

        foreach ($cables as $cable) {
            $label = '#'.$cable['id'].(($cable['label'] ?? '') !== '' ? " ({$cable['label']})" : '');
            $pairs = $this->pairs($cable, $reason);

            if ($pairs === null) {
                $stats['skipped']++;
                $skipReasons[$reason] = ($skipReasons[$reason] ?? 0) + 1;
                Log::debug("[physical-links] Câble {$label} ignoré : {$reason}");

                continue;
            }

            foreach ($pairs as $n => [$a, $b]) {
                $src = $devices[(string) ($a['object']['device']['id'] ?? '')] ?? null;
                $dest = $devices[(string) ($b['object']['device']['id'] ?? '')] ?? null;

                if ($src === null || $dest === null) {
                    $stats['skipped']++;
                    $skipReasons['extrémité sur un device absent de Mercator'] = ($skipReasons['extrémité sur un device absent de Mercator'] ?? 0) + 1;
                    Log::debug("[physical-links] Câble {$label} ignoré : extrémité sur un device absent de Mercator (rôle non routé, filtré, ou pas encore créé en dry-run)");

                    continue;
                }

                $key = $cable['id'].'#'.$n;
                $seen[$key] = true;
                $payload = $this->mapper->map($cable, $a, $b, $src, $dest);
                $this->applyOwnership($payload, $cable, $entities, $ownershipSupported, self::ENDPOINT);
                $this->upsert($mercator, $cable, $n, $payload, $byKey[$key] ?? null, $label, $dryRun, $perimeterId, $stats);
            }
        }

        foreach ($skipReasons as $reason => $count) {
            Log::info("[physical-links] {$count} câble(s) ou paire(s) ignoré(s) : {$reason}");
        }

        // ── 4. Liens orphelins ────────────────────────────────────────────────

        $this->cleanOrphans($mercator, $byKey, $seen, $outOfScope, $dryRun, $stats);

        return $stats;
    }

    private function upsert(MercatorClientInterface $mercator, array $cable, int $n, array $payload, ?array $existing, string $label, bool $dryRun, ?int $perimeterId, array &$stats): void
    {
        $tag = $n === 1 ? '{NETBOX}' : "{NETBOX-CABLE-{$n}}";
        $payload['ext_refs'] = $this->withNetboxRef($existing['ext_refs'] ?? null, $tag, (string) $cable['id']);

        if ($perimeterId !== null) {
            $payload['perimeter_id'] = $perimeterId;
        }

        $what = "câble {$label}".($n > 1 ? " paire {$n}" : '').' : '.($payload['src_port'] ?? '?').' ↔ '.($payload['dest_port'] ?? '?');

        try {
            if ($existing !== null && $this->isUnchanged($existing, $payload)) {
                $stats['unchanged']++;
            } elseif ($existing !== null) {
                if (! $dryRun) {
                    $mercator->update(self::ENDPOINT, (int) $existing['id'], $payload);
                }
                $stats['updated']++;
                Log::info("[physical-links] Mis à jour : {$what}");
            } else {
                Log::debug('[physical-links] CREATE — payload: '.json_encode($payload, JSON_UNESCAPED_UNICODE));
                if (! $dryRun) {
                    $mercator->create(self::ENDPOINT, $payload);
                }
                $stats['created']++;
                Log::info("[physical-links] Créé : {$what}");
            }
        } catch (Throwable $e) {
            $stats['errors']++;
            Log::error("[physical-links] Erreur sur le {$what} : ".$e->getMessage());
        }
    }

    /**
     * Paires de terminaisons à synchroniser, ou null (et $reason) si le câble est ignoré.
     *
     * @return array<int, array{0: array, 1: array}>|null paires numérotées à partir de 1
     */
    private function pairs(array $cable, ?string &$reason): ?array
    {
        $a = array_values($cable['a_terminations'] ?? []);
        $b = array_values($cable['b_terminations'] ?? []);
        $accepted = config('netbox.sync.power_cables')
            ? [...self::NETWORK_TERMINATIONS, ...self::POWER_TERMINATIONS]
            : self::NETWORK_TERMINATIONS;

        foreach ([...$a, ...$b] as $termination) {
            $type = (string) ($termination['object_type'] ?? '');

            if (! in_array($type, $accepted, true)) {
                $reason = match (true) {
                    in_array($type, self::POWER_TERMINATIONS, true) => "câble d'alimentation (NETBOX_SYNC_POWER_CABLES=false)",
                    $type === 'circuits.circuittermination' => 'extrémité sur un circuit',
                    default => "terminaison non prise en charge ({$type})",
                };

                return null;
            }
        }

        if ($a === [] || $b === []) {
            $reason = 'câble sans terminaison d\'un côté';

            return null;
        }

        if (count($a) !== count($b)) {
            $reason = 'nombre de terminaisons différent de part et d\'autre (breakout '.count($a).'↔'.count($b).')';
            Log::warning("[physical-links] Câble #{$cable['id']} : {$reason} — ignoré");

            return null;
        }

        $pairs = [];
        foreach ($a as $i => $termination) {
            $pairs[$i + 1] = [$termination, $b[$i]];
        }

        return $pairs;
    }

    /**
     * @return array<string, array{field: string, id: int}> id NetBox du device → extrémité
     */
    private function deviceIndex(MercatorClientInterface $mercator, ?int $perimeterId): array
    {
        $index = [];

        foreach (self::DEVICE_ENDPOINTS as $endpoint => $field) {
            try {
                $items = $this->onlyPerimeter($mercator->getAll($endpoint), $perimeterId);
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), ': 404')) {
                    continue;
                }
                throw $e;
            }

            foreach ($this->indexByNetboxId($items) as $netboxId => $item) {
                $index[$netboxId] = ['field' => $field, 'id' => (int) $item['id']];
            }
        }

        return $index;
    }

    /**
     * Clé "<id câble>#<n° de paire>" d'un lien tagué, ou null.
     */
    private function linkKey(?string $extRefs): ?string
    {
        if (($id = $this->extractNetboxId($extRefs)) !== null) {
            return "{$id}#1";
        }

        if (preg_match('/\{NETBOX-CABLE-(\d+)\}(\d+)/', (string) $extRefs, $m)) {
            return ((int) $m[2]).'#'.((int) $m[1]);
        }

        return null;
    }

    private function withStatus(array $cables, array $statuses): array
    {
        if ($statuses === []) {
            return $cables;
        }

        return array_values(array_filter($cables, fn ($c) => in_array(mb_strtolower((string) ($c['status']['value'] ?? '')), $statuses, true)));
    }

    /**
     * Liens tagués non revus pendant ce run : supprimés (delete), description préfixée de
     * « [OLD] » (old — un lien n'a pas de nom), ou conservés (keep). Un lien dont le câble
     * est hors des filtres de périmètre est conservé.
     */
    private function cleanOrphans(MercatorClientInterface $mercator, array $byKey, array $seen, array $outOfScope, bool $dryRun, array &$stats): void
    {
        $mode = (string) config('netbox.sync.orphans', 'delete');

        if ($mode === 'keep') {
            return;
        }

        foreach ($byKey as $key => $link) {
            $cableId = explode('#', $key)[0];

            if (isset($seen[$key]) || isset($outOfScope[$cableId])) {
                continue;
            }

            try {
                if ($mode === 'delete') {
                    if (! $dryRun) {
                        $mercator->delete(self::ENDPOINT, (int) $link['id']);
                    }
                    $stats['deleted']++;
                    Log::info("[physical-links] Supprimé : lien #{$link['id']} (câble NetBox #{$cableId} absent ou non synchronisable)");
                } elseif (! str_starts_with((string) ($link['description'] ?? ''), '[OLD]')) {
                    if (! $dryRun) {
                        $mercator->update(self::ENDPOINT, (int) $link['id'], ['description' => trim('[OLD] '.($link['description'] ?? ''))]);
                    }
                    $stats['marked_old']++;
                    Log::info("[physical-links] Marqué OLD : lien #{$link['id']} (câble NetBox #{$cableId})");
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[physical-links] Erreur nettoyage du lien #{$link['id']} : ".$e->getMessage());
            }
        }
    }
}
