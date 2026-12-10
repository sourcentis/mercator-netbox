<?php

namespace App\Commands;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\DeviceRoleRouter;
use App\Services\Netbox\Handlers\ClusterSyncHandler;
use App\Services\Netbox\Handlers\Devices\PeripheralSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhoneSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalRouterSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalSecurityDeviceSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalServerSyncHandler;
use App\Services\Netbox\Handlers\Devices\PhysicalSwitchSyncHandler;
use App\Services\Netbox\Handlers\Devices\StorageDeviceSyncHandler;
use App\Services\Netbox\Handlers\Devices\WifiTerminalSyncHandler;
use App\Services\Netbox\Handlers\Devices\WorkstationSyncHandler;
use App\Services\Netbox\Handlers\Entities\OwnerGroupSyncHandler;
use App\Services\Netbox\Handlers\Entities\OwnerSyncHandler;
use App\Services\Netbox\Handlers\Entities\TenantGroupSyncHandler;
use App\Services\Netbox\Handlers\Entities\TenantSyncHandler;
use App\Services\Netbox\Handlers\LocationSyncHandler;
use App\Services\Netbox\Handlers\PrefixSyncHandler;
use App\Services\Netbox\Handlers\RackSyncHandler;
use App\Services\Netbox\Handlers\SiteSyncHandler;
use App\Services\Netbox\Handlers\VirtualMachineSyncHandler;
use App\Services\Netbox\Handlers\VlanSyncHandler;
use App\Services\Netbox\Handlers\VrfSyncHandler;
use App\Services\Netbox\Links\ClusterLinkSyncService;
use App\Services\Netbox\Links\PhysicalLinkSyncService;
use App\Services\Netbox\Links\VmLinkSyncService;
use App\Services\Netbox\NetboxSyncService;
use App\Services\Netbox\SyncFilters;
use App\Services\Netbox\SyncPlan;
use Illuminate\Support\Facades\Log;
use LaravelZero\Framework\Commands\Command;
use Throwable;

class NetboxSyncCommand extends Command
{
    protected $signature = 'netbox:sync
                            {--dry-run : Simule la synchronisation sans écrire}
                            {--type=* : Types à synchroniser (répétable ou séparés par des virgules). Défaut : tous}
                            {--site= : Slugs de sites NetBox, séparés par des virgules (priorité sur NETBOX_SITES)}
                            {--tenant= : Slugs de tenants NetBox, séparés par des virgules (priorité sur NETBOX_TENANTS)}
                            {--perimeter= : ID du périmètre Mercator synchronisé : seuls ses objets sont réconciliés et nettoyés (priorité sur MERCATOR_PERIMETER_ID)}';

    protected $description = 'Synchronise l\'inventaire NetBox vers Mercator';

    private const ORPHAN_MODES = ['delete', 'old', 'keep'];

    /**
     * Type → handler synchronisé par NetboxSyncService. Les types de SyncPlan::ORDER
     * absents de cette table ne sont pas encore disponibles (incréments suivants).
     *
     * @var array<string, class-string<SyncHandler>>
     */
    private array $handlers = [
        'sites' => SiteSyncHandler::class,
        'locations' => LocationSyncHandler::class,
        'racks' => RackSyncHandler::class,
        'tenant_groups' => TenantGroupSyncHandler::class,
        'tenants' => TenantSyncHandler::class,
        'owner_groups' => OwnerGroupSyncHandler::class,
        'owners' => OwnerSyncHandler::class,
        'networks' => VrfSyncHandler::class,
        'vlans' => VlanSyncHandler::class,
        'subnetworks' => PrefixSyncHandler::class,
        'physical_switches' => PhysicalSwitchSyncHandler::class,
        'physical_routers' => PhysicalRouterSyncHandler::class,
        'physical_security_devices' => PhysicalSecurityDeviceSyncHandler::class,
        'physical_servers' => PhysicalServerSyncHandler::class,
        'storage_devices' => StorageDeviceSyncHandler::class,
        'wifi_terminals' => WifiTerminalSyncHandler::class,
        'peripherals' => PeripheralSyncHandler::class,
        'phones' => PhoneSyncHandler::class,
        'workstations' => WorkstationSyncHandler::class,
        'clusters' => ClusterSyncHandler::class,
        'logical_servers' => VirtualMachineSyncHandler::class,
    ];

    /**
     * Type de lien → service : relations entre objets déjà synchronisés, mises à jour
     * sans écraser les liens des autres sources (cf. MergesNetboxRelations).
     *
     * @var array<string, class-string>
     */
    private array $links = [
        'vm_links' => VmLinkSyncService::class,
        'cluster_links' => ClusterLinkSyncService::class,
    ];

    public function handle(
        NetboxClientInterface $netbox,
        MercatorClientInterface $mercator,
        SyncPlan $plan,
        NetboxSyncService $syncService,
        DeviceRoleRouter $router,
    ): int {
        $dryRun = $this->option('dry-run') || config('netbox.sync.dry_run');
        $start = microtime(true);

        $this->line('');
        $this->line('<fg=cyan>╔══════════════════════════════════════╗</>');
        $this->line('<fg=cyan>║  Mercator ← NetBox Synchronisation   ║</>');
        $this->line('<fg=cyan>╚══════════════════════════════════════╝</>');

        if ($dryRun) {
            $this->line('  <fg=yellow>» Mode DRY-RUN — aucune écriture</>');
        }

        // ── Configuration ────────────────────────────────────────────────────

        $orphans = (string) config('netbox.sync.orphans', 'delete');

        if (! in_array($orphans, self::ORPHAN_MODES, true)) {
            $this->error("NETBOX_ORPHANS invalide : « {$orphans} » (valeurs acceptées : ".implode(', ', self::ORPHAN_MODES).')');

            return self::FAILURE;
        }

        if ($orphans !== 'delete') {
            $this->line("  <fg=yellow>» Nettoyage des orphelins : {$orphans}</>");
        }

        // ── Routage des devices par rôle ─────────────────────────────────────

        foreach ($router->conflicts() as $role => $deviceTypes) {
            $this->error("Rôle de device « {$role} » routé vers plusieurs types (".implode(', ', $deviceTypes).') : corrigez NETBOX_DEVICE_ROLES_*');
        }

        if ($router->conflicts() !== []) {
            return self::FAILURE;
        }

        // ── Filtres NetBox ───────────────────────────────────────────────────

        $filters = SyncFilters::fromConfig($this->option('site'), $this->option('tenant'));

        if ($filters->isRestrictive()) {
            $this->line('  <fg=yellow>» Filtres NetBox : '.$filters->describe().'</>');
        }

        // ── Périmètre Mercator ───────────────────────────────────────────────

        $perimeterOption = $this->option('perimeter');

        if ($perimeterOption !== null && ! ctype_digit((string) $perimeterOption)) {
            $this->error("Option --perimeter invalide : « {$perimeterOption} » (identifiant numérique attendu)");

            return self::FAILURE;
        }

        $perimeterId = $perimeterOption !== null
            ? (int) $perimeterOption
            : config('netbox.mercator.perimeter_id');

        if ($perimeterId !== null) {
            $this->line("  <fg=yellow>» Périmètre Mercator : {$perimeterId}</>");
        }

        // ── Types à synchroniser ─────────────────────────────────────────────

        $enabledOptIns = array_values(array_filter(
            SyncPlan::OPT_IN,
            fn ($type) => (bool) config("netbox.sync.{$type}", false)
        ));
        $resolved = $plan->resolve($this->option('type') ?: [], $enabledOptIns);

        foreach ($resolved['unknown'] as $type) {
            $this->warn("  Type inconnu : {$type} (types valides : ".implode(', ', SyncPlan::ORDER).')');
        }

        foreach ($resolved['skipped_links'] as $link) {
            Log::info("[{$link}] Types liés non synchronisés dans ce run — {$link} ignoré (demandez-le explicitement avec --type={$link})");
        }

        $types = $resolved['types'];

        if ($types === []) {
            $this->error('Aucun type à synchroniser');

            return self::FAILURE;
        }

        $this->line('');

        // ── Connexions ───────────────────────────────────────────────────────

        try {
            $this->line('  Connexion NetBox…');
            $status = $netbox->status();
            $this->line('  <fg=green>✔ NetBox connecté (version '.($status['netbox-version'] ?? '?').')</>');

            $this->line('  Authentification Mercator…');
            $mercator->authenticate();
            $this->line('  <fg=green>✔ Mercator connecté</>');

            if ($perimeterId !== null) {
                $exists = $mercator->perimeterExists($perimeterId);

                if ($exists === false) {
                    $this->error("Le périmètre Mercator {$perimeterId} n'existe pas");

                    return self::FAILURE;
                }

                if ($exists === null) {
                    Log::warning("[perimeter] Existence du périmètre Mercator {$perimeterId} non vérifiable (permission « configure » requise) — un périmètre invalide sera rejeté objet par objet (HTTP 422)");
                }
            }
        } catch (Throwable $e) {
            $this->error('Échec de la connexion : '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line('');
        $globalStats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'marked_old' => 0, 'errors' => 0];

        // ── Synchronisation par type (ordre imposé, cf. SyncPlan::ORDER) ─────

        foreach ($types as $type) {
            $this->line("  <fg=cyan>─── {$type} ───</>");

            if ($type === 'physical_links') {
                try {
                    $stats = app(PhysicalLinkSyncService::class)->sync($netbox, $mercator, $dryRun, $perimeterId, $filters);
                    $this->line(sprintf(
                        '  <fg=green>+%d créés</>  <fg=yellow>~%d mis à jour</>  <fg=gray>=%d inchangés</>  <fg=red>-%d supprimés</>  <fg=gray>%d OLD</>  <fg=gray>%d ignorés</>  <fg=red>%d erreurs</>',
                        $stats['created'], $stats['updated'], $stats['unchanged'], $stats['deleted'], $stats['marked_old'], $stats['skipped'], $stats['errors'],
                    ));
                    $this->mergeStats($globalStats, $stats);
                } catch (Throwable $e) {
                    $this->error('  Erreur lors de la sync physical_links : '.$e->getMessage());
                    Log::error('[physical_links] Synchronisation interrompue : '.$e->getMessage());
                    $globalStats['errors']++;
                }
                $this->line('');

                continue;
            }

            if (isset($this->links[$type])) {
                try {
                    $stats = app($this->links[$type])->sync($netbox, $mercator, $dryRun, $perimeterId, $filters);
                    $this->line(sprintf(
                        '  <fg=yellow>~%d mis à jour</>  <fg=gray>=%d inchangés</>  <fg=gray>%d ignorés</>  <fg=red>%d erreurs</>',
                        $stats['updated'], $stats['unchanged'], $stats['skipped'], $stats['errors'],
                    ));
                    $globalStats['updated'] += $stats['updated'];
                    $globalStats['unchanged'] += $stats['unchanged'];
                    $globalStats['errors'] += $stats['errors'];
                } catch (Throwable $e) {
                    $this->error("  Erreur lors de la sync {$type} : ".$e->getMessage());
                    Log::error("[{$type}] Synchronisation interrompue : ".$e->getMessage());
                    $globalStats['errors']++;
                }
                $this->line('');

                continue;
            }

            if (! isset($this->handlers[$type])) {
                $this->warn('  Type non encore disponible dans cette version du connecteur — ignoré');
                $this->line('');

                continue;
            }

            // Type d'équipement sans rôle routé : ignoré, sans quoi ses objets Mercator non
            // tagués (gérés à la main ou par une autre source) seraient marqués [OLD].
            if (in_array($type, SyncPlan::DEVICE_TYPES, true) && $router->rolesFor($type) === []) {
                $this->line('  <fg=gray>Aucun rôle de device routé vers ce type (NETBOX_DEVICE_ROLES_*) — ignoré</>');
                $this->line('');

                continue;
            }

            try {
                $stats = $syncService->sync($netbox, $mercator, app($this->handlers[$type]), $dryRun, $perimeterId, $filters);

                if ($stats['endpoint_missing']) {
                    $this->warn('  Endpoint non disponible dans Mercator — type ignoré');
                } else {
                    $this->printStats($stats);
                    $this->mergeStats($globalStats, $stats);
                }
            } catch (Throwable $e) {
                $this->error("  Erreur lors de la sync {$type} : ".$e->getMessage());
                Log::error("[{$type}] Synchronisation interrompue : ".$e->getMessage());
                $globalStats['errors']++;
            }

            $this->line('');
        }

        $router->reportUnrouted();

        // ── Résumé final ─────────────────────────────────────────────────────

        $duration = round(microtime(true) - $start, 2);

        $this->line('<fg=cyan>─── Résumé ───────────────────────────────</>');
        $this->printStats($globalStats);
        $this->line("  <fg=gray>Durée : {$duration}s</>");
        $this->line('');

        return $globalStats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function printStats(array $stats): void
    {
        $this->line(
            sprintf(
                '  <fg=green>+%d créés</>  <fg=yellow>~%d mis à jour</>  <fg=gray>=%d inchangés</>  <fg=red>-%d supprimés</>  <fg=gray>%d OLD</>  <fg=red>%d erreurs</>',
                $stats['created'],
                $stats['updated'],
                $stats['unchanged'],
                $stats['deleted'],
                $stats['marked_old'],
                $stats['errors'],
            )
        );
    }

    private function mergeStats(array &$global, array $stats): void
    {
        foreach (['created', 'updated', 'unchanged', 'deleted', 'marked_old', 'errors'] as $key) {
            $global[$key] += ($stats[$key] ?? 0);
        }
    }
}
