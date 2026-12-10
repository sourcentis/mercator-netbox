<?php

namespace App\Services\Netbox;

use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Netbox\Concerns\AppliesOwnership;
use App\Services\Netbox\Concerns\ComparesMercatorValues;
use App\Services\Netbox\Concerns\FiltersMercatorPerimeter;
use App\Services\Netbox\Concerns\ReadsNetboxExtRefs;
use App\Services\Netbox\Contracts\DisambiguatesHomonymNames;
use App\Services\Netbox\Contracts\NetboxClientInterface;
use App\Services\Netbox\Contracts\PreparesContext;
use App\Services\Netbox\Contracts\ReportsOrphans;
use App\Services\Netbox\Contracts\RestrictsNameFallback;
use App\Services\Netbox\Contracts\SupportsBayResolution;
use App\Services\Netbox\Contracts\SupportsCustomExtRefsTag;
use App\Services\Netbox\Contracts\SupportsNetworkResolution;
use App\Services\Netbox\Contracts\SupportsVlanResolution;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Contracts\YieldsSharedRecords;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orchestration de la synchronisation d'un type NetBox vers Mercator, sur le modèle de
 * GlpiSyncService (mercator-glpi) : lecture NetBox, filtres, réconciliation par tag
 * ext_refs puis par nom, création / mise à jour, ext_refs et perimeter_id centralisés,
 * dry-run, nettoyage des orphelins, statistiques.
 */
class NetboxSyncService
{
    use AppliesOwnership;
    use ComparesMercatorValues;
    use FiltersMercatorPerimeter;
    use ReadsNetboxExtRefs;

    /** Longueur maximale d'un nom d'objet Mercator. */
    public const NAME_MAX_LENGTH = 64;

    /** Longueur maximale du champ ext_refs Mercator. */
    public const EXT_REFS_MAX_LENGTH = 255;

    public const DEFAULT_TAG = '{NETBOX}';

    /**
     * Champs lus par la requête « sonde » (sans filtre de périmètre) : de quoi appliquer
     * filterItem() (rôle d'un device…) et calculer les libellés d'homonymes. NetBox
     * ignore les champs inexistants pour un modèle donné.
     */
    private const PROBE_FIELDS = 'id,name,display,status,role,site,location,parent,group,tenant,cluster,scope,vid,prefix,vrf,rd,tags,_depth';

    /**
     * Références créées ou mises à jour pendant ce run, tous types confondus (même
     * forme que les index by_tag de buildReferenceIndexes()). Indispensable en dry-run :
     * rien n'étant écrit dans Mercator, les locations ne retrouveraient pas les sites
     * « créés » juste avant (ids négatifs locaux). Le service est une instance par run.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $runRefs = ['sites' => [], 'buildings' => [], 'bays' => [], 'vlans' => [], 'subnetworks' => [], 'networks' => [], 'entities' => []];

    /** Endpoint Mercator des Entités (sans owner_id / responsible_id). */
    private const ENTITIES_ENDPOINT = 'entities';

    /**
     * Références résolues par tag seul : type de référence → [endpoint Mercator, marqueur du
     * handler qui en a besoin (null : l'endpoint en cours de synchronisation)].
     */
    private const TAG_REFERENCES = [
        'bays' => ['bays', SupportsBayResolution::class],
        'vlans' => ['vlans', SupportsVlanResolution::class],
        'networks' => ['networks', SupportsNetworkResolution::class],
        'subnetworks' => ['subnetworks', null],
    ];

    /**
     * Collections Mercator de référence (sites, bâtiments, baies) déjà lues pendant ce
     * run, par périmètre : les neuf types de devices ne les relisent pas. Une collection
     * est oubliée dès que son propre type est synchronisé (elle change alors).
     *
     * @var array<string, array<int, array>>
     */
    private array $referenceCache = [];

    /**
     * Synchronise un type NetBox vers Mercator.
     *
     * $perimeterId : périmètre Mercator imposé aux objets créés ET mis à jour ; seuls les
     * objets de ce périmètre sont réconciliés, référencés et nettoyés (cf. README
     * « Périmètre Mercator »). null = aucun perimeter_id envoyé.
     *
     * $filters : filtres de périmètre NetBox (--site, --tenant, NETBOX_TAGS). Un objet
     * Mercator dont la source existe toujours dans NetBox mais est exclue par ces filtres
     * n'est jamais nettoyé.
     *
     * @return array{created: int, updated: int, unchanged: int, deleted: int, marked_old: int, errors: int, endpoint_missing: bool}
     */
    public function sync(
        NetboxClientInterface $netbox,
        MercatorClientInterface $mercator,
        SyncHandler $handler,
        bool $dryRun = false,
        ?int $perimeterId = null,
        ?SyncFilters $filters = null,
    ): array {
        $filters ??= new SyncFilters;
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'marked_old' => 0, 'errors' => 0, 'endpoint_missing' => false];
        $endpoint = $handler->mercatorEndpoint();
        $source = $handler->netboxEndpoint();
        $tag = $handler instanceof SupportsCustomExtRefsTag ? $handler->extRefsTag() : self::DEFAULT_TAG;

        // ── 1. Lecture NetBox (périmètre filtré côté serveur) ─────────────────
        // Le statut est filtré côté client : NetBox répond 400 à un statut qui n'est pas
        // un choix valide du modèle (« retired » existe pour un site, pas pour un rack),
        // alors que NETBOX_ALLOWED_STATUSES est partagé par plusieurs modèles.

        $baseParams = $handler->netboxQueryParams();
        $scopeParams = $handler->netboxScopeParams($filters);
        $statuses = $this->allowedStatuses($handler);

        $items = $netbox->getAll($source, $baseParams + $scopeParams);
        Log::debug("[{$endpoint}] {$source} : ".count($items).' objet(s) NetBox reçu(s)');

        $items = $this->applyItemFilter($handler, $items, $statuses, $endpoint);

        // ── 1b. Sonde hors filtres de périmètre ───────────────────────────────
        // Objets qui existent dans NetBox (statut et routage valides) mais sont hors du
        // périmètre filtré : ils ne doivent être ni nettoyés, ni changer de nom Mercator
        // (les groupes d'homonymes sont calculés sur l'ensemble).

        $outOfScopeIds = null;
        $homonymPopulation = $items;

        if ($scopeParams !== []) {
            $all = $this->applyItemFilter(
                $handler,
                $netbox->getAll($source, $baseParams + ['fields' => self::PROBE_FIELDS]),
                $statuses,
                $endpoint,
                quiet: true,
            );
            $inScope = array_fill_keys(array_map(fn ($i) => (string) $i['id'], $items), true);
            $outOfScopeIds = [];
            foreach ($all as $probe) {
                if (! isset($inScope[(string) $probe['id']])) {
                    $outOfScopeIds[(string) $probe['id']] = true;
                }
            }
            $homonymPopulation = $all;

            Log::debug("[{$endpoint}] Filtres de périmètre ({$filters->describe()}) : ".count($items).' objet(s) retenu(s), '.count($outOfScopeIds).' hors périmètre (conservés dans Mercator)');
        }

        // Objets arborescents (locations…) : parents avant enfants. NetBox fournit _depth ;
        // pour les autres modèles le tri est un no-op (usort est stable).
        usort($items, fn ($a, $b) => ($a['_depth'] ?? 0) <=> ($b['_depth'] ?? 0));

        // ── 2. Lecture Mercator ───────────────────────────────────────────────

        unset($this->referenceCache[$endpoint.'|'.$perimeterId]);

        try {
            $mercatorItems = $this->onlyPerimeter($mercator->getAll($endpoint), $perimeterId);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), ': 404')) {
                Log::warning("[{$endpoint}] Endpoint non disponible dans Mercator (404) — synchronisation ignorée");
                $stats['endpoint_missing'] = true;

                return $stats;
            }
            throw $e;
        }

        Log::debug("[{$endpoint}] Mercator : ".count($mercatorItems).' objet(s) existant(s)'.($perimeterId !== null ? " dans le périmètre {$perimeterId}" : ''));

        $context = [
            'endpoint' => $endpoint,
            'refs' => $this->buildReferenceIndexes($mercator, $handler, $perimeterId, $mercatorItems),
        ];

        if ($handler instanceof PreparesContext) {
            $context += $handler->prepareContext($homonymPopulation);
        }

        $ownership = $endpoint !== self::ENTITIES_ENDPOINT;
        $ownershipSupported = $ownership && $this->ownershipSupported($mercatorItems);

        // ── 3. Index de réconciliation ────────────────────────────────────────
        // Par tag ext_refs ({NETBOX}<id>) d'abord ; le nom (minuscules) ne sert que de
        // repli pour les objets Mercator pas encore tagués par ce handler.

        $byNetboxId = [];
        $untaggedByName = [];
        $reservedNames = [];

        foreach ($mercatorItems as $item) {
            $name = mb_strtolower((string) ($item['name'] ?? ''));
            $netboxId = $this->extractNetboxId($item['ext_refs'] ?? null, $tag);

            if ($netboxId !== null) {
                $byNetboxId[$netboxId] = $item;
            } else {
                $untaggedByName[$name][] = $item;
            }

            $reservedNames[$name] ??= $item['id'];
        }

        $homonymLabels = $handler instanceof DisambiguatesHomonymNames ? $this->computeHomonymLabels($handler, $homonymPopulation) : [];

        // ── 4. NetBox → Mercator : créer ou mettre à jour ─────────────────────

        $matched = []; // id Mercator => id NetBox

        foreach ($items as $item) {
            $netboxId = (string) $item['id'];
            $label = $item['display'] ?? $item['name'] ?? "#{$netboxId}";

            try {
                $payload = $handler->map($item, $context);
                $payload['name'] = $this->normalizeName($payload['name'] ?? null, $item, $endpoint);

                if ($ownership) {
                    $this->applyOwnership($payload, $item, $context['refs']['entities'], $ownershipSupported, $endpoint);
                }

                if (isset($homonymLabels[$netboxId])) {
                    $payload['name'] = $this->withNameSuffix($payload['name'], $homonymLabels[$netboxId]);
                    Log::debug("[{$endpoint}] Homonyme NetBox : {$label} (#{$netboxId}) → « {$payload['name']} »");
                }

                $existing = $byNetboxId[$netboxId]
                    ?? $this->nameFallback($handler, $payload, $untaggedByName[mb_strtolower($payload['name'])] ?? [], $matched);

                if ($existing !== null && $handler instanceof YieldsSharedRecords && $this->carriesAnyTag($existing, $handler->yieldsTo())) {
                    $payload['name'] = (string) $existing['name'];
                    $payload = array_diff_key($payload, array_flip($handler->yieldedFields()));
                    Log::debug("[{$endpoint}] {$label} (#{$netboxId}) partage l'objet Mercator « {$existing['name']} » avec un modèle prioritaire : seul le tag {$tag} est ajouté");
                }

                $this->reserveName($endpoint, $payload, $existing, $netboxId, $reservedNames);

                $payload['ext_refs'] = $this->buildExtRefs($existing['ext_refs'] ?? null, $netboxId, $tag, $endpoint, $label);

                if ($perimeterId !== null) {
                    $payload['perimeter_id'] = $perimeterId;
                }

                if ($existing !== null && $this->isUnchanged($existing, $payload)) {
                    $mercatorId = $existing['id'];
                    $stats['unchanged']++;
                    Log::debug("[{$endpoint}] Inchangé : {$payload['name']}");
                } elseif ($existing !== null) {
                    $mercatorId = $existing['id'];
                    Log::debug("[{$endpoint}] UPDATE {$payload['name']} — payload: ".json_encode($payload, JSON_UNESCAPED_UNICODE));

                    if (! $dryRun) {
                        $mercator->update($endpoint, $mercatorId, $payload);
                    }
                    $stats['updated']++;
                    Log::info("[{$endpoint}] Mis à jour : {$payload['name']}");
                } else {
                    Log::debug("[{$endpoint}] CREATE {$payload['name']} — payload: ".json_encode($payload, JSON_UNESCAPED_UNICODE));

                    // Dry-run : id négatif local, pour que les objets suivants du run (enfants
                    // d'une location…) résolvent quand même leur référence.
                    $mercatorId = $dryRun ? -(int) $netboxId : ($mercator->create($endpoint, $payload)['id'] ?? null);
                    $stats['created']++;
                    Log::info("[{$endpoint}] Créé : {$payload['name']}");
                }

                if ($mercatorId === null) {
                    continue;
                }

                $matched[$mercatorId] ??= $netboxId;

                // Index de références mis à jour en cours de boucle : les objets suivants du
                // run (location enfant…) résolvent cet objet. Les noms sont réservés par
                // reserveName() : un nom déjà pris n'est jamais renvoyé (pas de 422).
                $this->indexReference($context, $endpoint, $netboxId, $mercatorId, $payload, $tag);
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[{$endpoint}] Erreur sur {$label} (#{$netboxId}) : ".$e->getMessage());
            }
        }

        // ── 5. Nettoyage des orphelins ────────────────────────────────────────

        if ($handler instanceof ReportsOrphans) {
            $this->reportOrphans($endpoint, $mercatorItems, $matched, $outOfScopeIds, $tag);
        } elseif ($handler->processOrphans()) {
            $this->cleanOrphans($mercator, $handler, $mercatorItems, $matched, $outOfScopeIds, $tag, $dryRun, $stats);
        }

        Log::debug(sprintf(
            '[%s] Stats : +%d créés, ~%d mis à jour, =%d inchangés, -%d supprimés, %d OLD, %d erreurs',
            $endpoint, $stats['created'], $stats['updated'], $stats['unchanged'], $stats['deleted'], $stats['marked_old'], $stats['errors'],
        ));

        return $stats;
    }

    // -------------------------------------------------------------------------
    // Filtres NetBox
    // -------------------------------------------------------------------------

    /**
     * Statuts acceptés pour le handler (valeurs NetBox, minuscules) :
     * NETBOX_ALLOWED_STATUSES_<FAMILLE>, à défaut NETBOX_ALLOWED_STATUSES ; [] = tous.
     */
    private function allowedStatuses(SyncHandler $handler): array
    {
        $family = $handler->netboxStatusFamily();

        if ($family === null) {
            return [];
        }

        $statuses = config("netbox.allowed_statuses.{$family}", []) ?: config('netbox.allowed_statuses.default', []);

        return array_values(array_map(fn ($s) => mb_strtolower(trim((string) $s)), $statuses));
    }

    /**
     * Filtre de statut puis filtre propre au handler (routage par rôle…). Un objet
     * exclu ici est orphelin dans Mercator (règle A : seuls les filtres de périmètre
     * protègent du nettoyage).
     */
    private function applyItemFilter(SyncHandler $handler, array $items, array $statuses, string $endpoint, bool $quiet = false): array
    {
        $before = count($items);

        if ($statuses !== []) {
            $items = array_filter($items, fn ($item) => in_array(
                mb_strtolower((string) ($item['status']['value'] ?? $item['status'] ?? '')),
                $statuses,
                true
            ));

            if (! $quiet && ($excluded = $before - count($items)) > 0) {
                Log::debug("[{$endpoint}] Statut : {$excluded} objet(s) exclu(s) (statuts acceptés : ".implode(', ', $statuses).')');
            }
        }

        $afterStatus = count($items);
        $items = array_values(array_filter($items, fn ($item) => $handler->filterItem($item)));

        if (! $quiet && $afterStatus !== count($items)) {
            Log::debug("[{$endpoint}] Filtre : ".($afterStatus - count($items)).' objet(s) exclu(s), '.count($items).' conservé(s)');
        }

        return $items;
    }

    // -------------------------------------------------------------------------
    // Références Mercator (site_id, building_id, bay_id)
    // -------------------------------------------------------------------------

    /**
     * Index de résolution des références de localisation, restreints au périmètre (cf.
     * Mappers\Concerns\ResolvesLocation). L'endpoint en cours de synchronisation n'est
     * pas relu : ses objets viennent d'être chargés.
     */
    private function buildReferenceIndexes(MercatorClientInterface $mercator, SyncHandler $handler, ?int $perimeterId, array $currentItems): array
    {
        $endpoint = $handler->mercatorEndpoint();
        $load = fn (string $ep) => $ep === $endpoint
            ? $currentItems
            : $this->referenceCache[$ep.'|'.$perimeterId] ??= $this->onlyPerimeter($mercator->getAll($ep), $perimeterId);

        $refs = ['sites' => ['by_tag' => [], 'by_name' => []], 'buildings' => ['by_tag' => [], 'by_name' => []]];

        foreach ($load('sites') as $site) {
            if (($id = $this->extractNetboxId($site['ext_refs'] ?? null, self::DEFAULT_TAG)) !== null) {
                $refs['sites']['by_tag'][$id] = $site['id'];
            }
            $refs['sites']['by_name'][mb_strtolower(trim((string) $site['name']))] ??= $site['id'];
        }

        foreach ($load('buildings') as $building) {
            $entry = ['id' => $building['id'], 'site_id' => isset($building['site_id']) ? (int) $building['site_id'] : null];
            if (($id = $this->extractNetboxId($building['ext_refs'] ?? null, self::DEFAULT_TAG)) !== null) {
                $refs['buildings']['by_tag'][$id] = $entry;
            }
            $refs['buildings']['by_name'][mb_strtolower(trim((string) $building['name']))][] = $entry;
        }

        foreach (self::TAG_REFERENCES as $kind => [$referenceEndpoint, $marker]) {
            $refs[$kind] = ['by_tag' => []];
            $needed = $marker === null ? $referenceEndpoint === $endpoint : $handler instanceof $marker;

            if ($needed) {
                foreach ($load($referenceEndpoint) as $item) {
                    if (($id = $this->extractNetboxId($item['ext_refs'] ?? null, self::DEFAULT_TAG)) !== null) {
                        $refs[$kind]['by_tag'][$id] = $item['id'];
                    }
                }
            }
        }

        // Entités issues de NetBox (owner_id, responsible_id, parent_entity_id).
        $refs['entities'] = $this->entityIndex($load(self::ENTITIES_ENDPOINT));

        // Références de ce run (en dry-run, les seules connues pour les objets « créés »).
        foreach ($this->runRefs as $kind => $byTag) {
            if ($kind === 'entities') {
                foreach ($byTag as $entityTag => $ids) {
                    $refs['entities'][$entityTag] = $ids + $refs['entities'][$entityTag];
                }

                continue;
            }
            $refs[$kind]['by_tag'] = $byTag + $refs[$kind]['by_tag'];
        }

        return $refs;
    }

    /**
     * Après création / mise à jour : rend l'objet résolvable par les objets suivants du
     * même run (location enfant → bâtiment parent créé à l'instant).
     */
    private function indexReference(array &$context, string $endpoint, string $netboxId, int $mercatorId, array $payload, string $tag): void
    {
        if ($endpoint === self::ENTITIES_ENDPOINT) {
            $context['refs']['entities'][$tag][$netboxId] = $mercatorId;
            $this->runRefs['entities'][$tag][$netboxId] = $mercatorId;

            return;
        }

        [$kind, $value] = match ($endpoint) {
            'sites' => ['sites', $mercatorId],
            'buildings' => ['buildings', ['id' => $mercatorId, 'site_id' => $payload['site_id'] ?? null]],
            'bays' => ['bays', $mercatorId],
            'vlans' => ['vlans', $mercatorId],
            'subnetworks' => ['subnetworks', $mercatorId],
            'networks' => ['networks', $mercatorId],
            default => [null, null],
        };

        if ($kind !== null) {
            $context['refs'][$kind]['by_tag'][$netboxId] = $value;
            $this->runRefs[$kind][$netboxId] = $value;
        }
    }

    // -------------------------------------------------------------------------
    // Réconciliation et noms
    // -------------------------------------------------------------------------

    /**
     * Repli par nom, parmi les seuls objets Mercator sans tag de ce handler (créés à la
     * main, ou par une autre source) : premier candidat accepté par le handler (cf.
     * RestrictsNameFallback) et pas déjà réconcilié avec un autre objet NetBox du run.
     * Un objet tagué d'un autre id NetBox n'est jamais repris par nom (site renommé…).
     */
    private function nameFallback(SyncHandler $handler, array $payload, array $candidates, array $matched): ?array
    {
        foreach ($candidates as $candidate) {
            if (isset($matched[$candidate['id']])) {
                continue;
            }

            if ($handler instanceof RestrictsNameFallback && ! $handler->acceptsNameFallback($candidate, $payload)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Si le nom voulu est déjà porté par un AUTRE objet Mercator du périmètre (Mercator
     * impose un nom unique par périmètre), l'objet NetBox prend le suffixe "(#<id>)" pour
     * éviter un 422 « name has already been taken ». Le nom retenu est réservé pour la
     * suite du run. Situation transitoire en général (objet renommé dans NetBox puis
     * traité plus loin dans le run) : le run suivant rétablit le nom sans suffixe.
     */
    private function reserveName(string $endpoint, array &$payload, ?array $existing, string $netboxId, array &$reservedNames): void
    {
        $key = mb_strtolower($payload['name']);
        $holder = $reservedNames[$key] ?? null;

        if ($holder !== null && $holder !== ($existing['id'] ?? null)) {
            $base = $payload['name'];
            $payload['name'] = $this->withNameSuffix($payload['name'], '#'.$netboxId);
            Log::warning("[{$endpoint}] Nom « {$base} » déjà pris dans Mercator (#{$holder}) → objet NetBox #{$netboxId} nommé « {$payload['name']} »");
            $key = mb_strtolower($payload['name']);
        }

        if ($existing !== null) {
            $current = mb_strtolower((string) $existing['name']);
            if (($reservedNames[$current] ?? null) === $existing['id']) {
                unset($reservedNames[$current]);
            }
        }

        $reservedNames[$key] = $existing['id'] ?? 'pending:'.$netboxId;
    }

    /**
     * Libellé de suffixe de chaque objet homonyme : premier niveau de homonymLabels()
     * qui distingue tous les objets du groupe, sinon "#<id NetBox>". Indépendant de
     * l'ordre des objets.
     *
     * @return array<string, string> id NetBox → libellé
     */
    private function computeHomonymLabels(DisambiguatesHomonymNames $handler, array $population): array
    {
        $groups = [];
        foreach ($population as $item) {
            // Un préfixe NetBox n'a pas de nom : il est nommé (et regroupé) par son préfixe.
            $name = mb_strtolower(trim((string) ($item['name'] ?? $item['prefix'] ?? '')));
            if ($name !== '') {
                $groups[$name][] = $item;
            }
        }

        $labels = [];

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }

            $candidates = [];
            foreach ($group as $item) {
                $candidates[(string) $item['id']] = array_map(fn ($l) => trim((string) $l), $handler->homonymLabels($item));
            }

            $chosen = null;
            $levels = max(array_map('count', $candidates));

            for ($level = 0; $level < $levels && $chosen === null; $level++) {
                $attempt = [];
                foreach ($candidates as $id => $list) {
                    $attempt[$id] = ($list[$level] ?? '') !== '' ? $list[$level] : '#'.$id;
                }

                if (count(array_unique(array_map('mb_strtolower', $attempt))) === count($attempt)) {
                    $chosen = $attempt;
                }
            }

            foreach (array_keys($candidates) as $id) {
                $labels[(string) $id] = $chosen[$id] ?? '#'.$id;
            }
        }

        return $labels;
    }

    /**
     * Nom Mercator : nom mappé, à défaut le display NetBox (objet sans nom), tronqué à
     * NAME_MAX_LENGTH caractères.
     */
    private function normalizeName(mixed $name, array $item, string $endpoint): string
    {
        $name = trim((string) $name);

        if ($name === '') {
            $name = trim((string) ($item['display'] ?? '')) ?: "#{$item['id']}";
            Log::warning("[{$endpoint}] Objet NetBox #{$item['id']} sans nom — nommé « {$name} »");
        }

        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            $short = rtrim(mb_substr($name, 0, self::NAME_MAX_LENGTH));
            Log::warning("[{$endpoint}] Nom de l'objet NetBox #{$item['id']} tronqué à ".self::NAME_MAX_LENGTH." caractères : « {$short} »");
            $name = $short;
        }

        return $name;
    }

    /**
     * Ajoute " (<label>)" en tronquant le nom de base pour respecter NAME_MAX_LENGTH.
     */
    private function withNameSuffix(string $name, string $label): string
    {
        $suffix = " ({$label})";
        $room = self::NAME_MAX_LENGTH - mb_strlen($suffix);

        if ($room < 3) {
            $suffix = mb_substr($suffix, 0, self::NAME_MAX_LENGTH - 3);
            $room = 3;
        }

        return rtrim(mb_substr($name, 0, $room)).$suffix;
    }

    // -------------------------------------------------------------------------
    // Orphelins
    // -------------------------------------------------------------------------

    /**
     * Objets Mercator tagués par ce handler dont la source a disparu de NetBox : signalés,
     * jamais supprimés ni renommés (cf. ReportsOrphans).
     */
    private function reportOrphans(string $endpoint, array $mercatorItems, array $matched, ?array $outOfScopeIds, string $tag): void
    {
        foreach ($mercatorItems as $item) {
            $netboxId = $this->extractNetboxId($item['ext_refs'] ?? null, $tag);

            if ($netboxId === null || isset($matched[$item['id']]) || isset($outOfScopeIds[$netboxId])) {
                continue;
            }

            Log::warning("[{$endpoint}] « {$item['name']} » : {$tag}{$netboxId} absent de NetBox — objet conservé (jamais supprimé par le connecteur), à vérifier");
        }
    }

    private function carriesAnyTag(array $item, array $tags): bool
    {
        foreach ($tags as $tag) {
            if ($this->extractNetboxId($item['ext_refs'] ?? null, $tag) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Objet Mercator non réconcilié pendant ce run, selon NETBOX_ORPHANS :
     * - tagué par ce handler, source absente de NetBox (ou exclue par statut / filtre
     *   du handler) : supprimé (delete) ou marqué [OLD] (old) ;
     * - tagué, source hors des filtres de périmètre (--site…) : conservé ;
     * - non tagué, sans autre référence ext_refs (créé à la main) : marqué [OLD] — sauf
     *   avec un filtre de périmètre actif (appartenance au périmètre indéterminable) ;
     * - portant seulement les références d'autres sources ({GLPI}…, autre tag NetBox) :
     *   jamais touché.
     * keep : aucun nettoyage.
     */
    private function cleanOrphans(
        MercatorClientInterface $mercator,
        SyncHandler $handler,
        array $mercatorItems,
        array $matched,
        ?array $outOfScopeIds,
        string $tag,
        bool $dryRun,
        array &$stats,
    ): void {
        $endpoint = $handler->mercatorEndpoint();
        $mode = (string) config('netbox.sync.orphans', 'delete');

        if ($mode === 'keep') {
            Log::debug("[{$endpoint}] NETBOX_ORPHANS=keep : nettoyage des orphelins désactivé");

            return;
        }

        $untaggedSkipped = 0;

        foreach ($mercatorItems as $item) {
            if (isset($matched[$item['id']])) {
                continue;
            }

            $name = (string) ($item['name'] ?? '');
            $extRefs = trim((string) ($item['ext_refs'] ?? ''));
            $netboxId = $this->extractNetboxId($extRefs, $tag);

            if ($netboxId === null && $extRefs !== '') {
                Log::debug("[{$endpoint}] Nettoyage ignoré (références d'une autre source : {$extRefs}) : {$name}");

                continue;
            }

            if ($netboxId !== null && isset($outOfScopeIds[$netboxId])) {
                Log::debug("[{$endpoint}] Conservé (hors des filtres de périmètre) : {$name}");

                continue;
            }

            if ($netboxId === null && $outOfScopeIds !== null) {
                $untaggedSkipped++;

                continue;
            }

            try {
                if ($netboxId !== null && $mode === 'delete') {
                    if (! $dryRun) {
                        $mercator->delete($endpoint, $item['id']);
                    }
                    $stats['deleted']++;
                    Log::info("[{$endpoint}] Supprimé : {$name} ({$tag}{$netboxId} absent de NetBox)");
                } elseif (! str_starts_with($name, '[OLD]')) {
                    $oldName = rtrim(mb_substr('[OLD] '.$name, 0, self::NAME_MAX_LENGTH));
                    if (! $dryRun) {
                        $mercator->update($endpoint, $item['id'], ['name' => $oldName]);
                    }
                    $stats['marked_old']++;
                    Log::info("[{$endpoint}] Marqué OLD : {$name}");
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[{$endpoint}] Erreur nettoyage {$name} : ".$e->getMessage());
            }
        }

        if ($untaggedSkipped > 0) {
            Log::info("[{$endpoint}] Filtre de périmètre actif : {$untaggedSkipped} objet(s) Mercator non tagué(s) non marqué(s) [OLD] (appartenance au périmètre indéterminable)");
        }
    }

    // -------------------------------------------------------------------------
    // ext_refs
    // -------------------------------------------------------------------------

    /**
     * ext_refs à envoyer : références des autres sources préservées (dans leur ordre),
     * puis le tag de ce handler. Au-delà de 255 caractères, warning sans troncature (les
     * références des autres sources ne sont jamais tronquées).
     */
    private function buildExtRefs(?string $existing, string $netboxId, string $tag, string $endpoint, string $label): string
    {
        $extRefs = $this->withNetboxRef($existing, $tag, $netboxId);

        if (strlen($extRefs) > self::EXT_REFS_MAX_LENGTH) {
            Log::warning("[{$endpoint}] ext_refs de {$label} dépasse ".self::EXT_REFS_MAX_LENGTH." caractères ({$extRefs}) : Mercator risque de le refuser");
        }

        return $extRefs;
    }
}
