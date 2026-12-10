<?php

namespace App\Services\Netbox\Mappers\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * Résolution des références de localisation NetBox (site, location, rack) vers les
 * objets Mercator (site_id, building_id, bay_id), sans appel HTTP : les index sont
 * construits par NetboxSyncService (context['refs'], cf. buildReferenceIndexes()).
 *
 *   refs.sites.by_tag[<id NetBox>]      => id Mercator      (tag {NETBOX}<id>)
 *   refs.sites.by_name[<nom minuscule>] => id Mercator      (repli : site pas encore tagué)
 *   refs.buildings.by_tag[<id NetBox>]  => ['id' => …, 'site_id' => …]
 *   refs.buildings.by_name[<nom>]       => liste de ['id' => …, 'site_id' => …]
 *   refs.bays.by_tag[<id NetBox>]       => id Mercator
 *
 * Les noms de locations NetBox n'étant uniques que par site, le repli par nom d'un
 * bâtiment n'est accepté que dans le même site Mercator.
 */
trait ResolvesLocation
{
    /** @var array<string, true> références déjà signalées (un warning par référence et par run) */
    private array $unresolvedWarned = [];

    protected function resolveSiteId(?array $site, array $context): ?int
    {
        if (! isset($site['id'])) {
            return null;
        }

        $refs = $context['refs']['sites'] ?? [];
        $id = $refs['by_tag'][(string) $site['id']]
            ?? $refs['by_name'][mb_strtolower(trim((string) ($site['name'] ?? '')))]
            ?? null;

        if ($id === null) {
            $this->warnUnresolved('site', $site, 'sites', $context);
        }

        return $id;
    }

    /**
     * @return array{id: int, site_id: ?int}|null
     */
    protected function resolveBuilding(?array $location, ?int $siteId, array $context): ?array
    {
        if (! isset($location['id'])) {
            return null;
        }

        $refs = $context['refs']['buildings'] ?? [];
        $building = $refs['by_tag'][(string) $location['id']] ?? null;

        if ($building === null) {
            foreach ($refs['by_name'][mb_strtolower(trim((string) ($location['name'] ?? '')))] ?? [] as $candidate) {
                if ($siteId !== null && $candidate['site_id'] === $siteId) {
                    $building = $candidate;
                    break;
                }
            }
        }

        if ($building === null) {
            $this->warnUnresolved('location', $location, 'locations', $context);
        }

        return $building;
    }

    protected function resolveBayId(?array $rack, array $context): ?int
    {
        if (! isset($rack['id'])) {
            return null;
        }

        $id = $context['refs']['bays']['by_tag'][(string) $rack['id']] ?? null;

        if ($id === null) {
            $this->warnUnresolved('rack', $rack, 'racks', $context);
        }

        return $id;
    }

    private function warnUnresolved(string $kind, array $ref, string $type, array $context): void
    {
        $key = $kind.'|'.$ref['id'];
        $label = $ref['display'] ?? $ref['name'] ?? '?';
        $endpoint = $context['endpoint'] ?? $type;
        $message = "[{$endpoint}] {$kind} NetBox « {$label} » (#{$ref['id']}) introuvable dans Mercator — référence laissée vide (synchronisez d'abord le type {$type})";

        if (isset($this->unresolvedWarned[$key])) {
            Log::debug($message);

            return;
        }

        $this->unresolvedWarned[$key] = true;
        Log::warning($message);
    }
}
