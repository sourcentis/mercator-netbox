<?php

namespace App\Services\Netbox\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * Propriétaire et responsable des objets d'infrastructure :
 *
 *   tenant NetBox → owner_id       (Entité Mercator {NETBOX-TENANT}<id>)
 *   owner NetBox  → responsible_id (Entité Mercator {NETBOX-OWNER}<id>)
 *
 * Résolution par tag uniquement. Un objet NetBox sans tenant / owner envoie null (un
 * retrait côté NetBox est reflété) ; un tenant / owner dont l'Entité est absente de
 * Mercator n'envoie rien (la valeur Mercator est conservée) et est signalé une fois.
 *
 * Mercator antérieur à décembre 2026 (pas de owner_id / responsible_id) : détecté
 * endpoint par endpoint sur les objets déjà lus ; le nom du tenant et de l'owner est
 * alors reporté dans la description.
 */
trait AppliesOwnership
{
    /** Tags ext_refs des Entités issues de NetBox. */
    public const ENTITY_TAGS = ['{NETBOX-TENANTGROUP}', '{NETBOX-TENANT}', '{NETBOX-OWNERGROUP}', '{NETBOX-OWNER}'];

    /** Champ Mercator → [champ NetBox, tag de l'Entité, type à synchroniser d'abord]. */
    private const OWNERSHIP_FIELDS = [
        'owner_id' => ['tenant', '{NETBOX-TENANT}', 'tenants'],
        'responsible_id' => ['owner', '{NETBOX-OWNER}', 'owners'],
    ];

    /** @var array<string, true> avertissements déjà émis (un par endpoint ou par référence) */
    private array $ownershipWarned = [];

    /**
     * Mercator gère owner_id / responsible_id sur cet endpoint ? Un endpoint vide ne permet
     * pas de le savoir : on suppose que oui (un Mercator ancien ignore les champs inconnus).
     */
    protected function ownershipSupported(array $mercatorItems): bool
    {
        $first = reset($mercatorItems);

        return $first === false || array_key_exists('owner_id', $first);
    }

    /**
     * Entités Mercator issues de NetBox : tag → id NetBox → id Mercator.
     *
     * @return array<string, array<string, int>>
     */
    protected function entityIndex(array $entities): array
    {
        $index = array_fill_keys(self::ENTITY_TAGS, []);

        foreach ($entities as $entity) {
            foreach (self::ENTITY_TAGS as $tag) {
                if (($id = $this->extractNetboxId($entity['ext_refs'] ?? null, $tag)) !== null) {
                    $index[$tag][$id] = (int) $entity['id'];
                }
            }
        }

        return $index;
    }

    /**
     * @param  array<string, array<string, int>>  $entities  index entityIndex()
     */
    protected function applyOwnership(array &$payload, array $item, array $entities, bool $supported, string $endpoint): void
    {
        if (! $supported) {
            $this->describeOwnership($payload, $item, $endpoint);

            return;
        }

        foreach (self::OWNERSHIP_FIELDS as $field => [$netboxField, $tag, $type]) {
            // Champ absent de l'objet NetBox (owner avant NetBox 4.5) : rien n'est envoyé.
            if (! array_key_exists($netboxField, $item)) {
                continue;
            }

            $ref = $item[$netboxField];

            if (! isset($ref['id'])) {
                $payload[$field] = null;

                continue;
            }

            $id = $entities[$tag][(string) $ref['id']] ?? null;

            if ($id !== null) {
                $payload[$field] = $id;

                continue;
            }

            $label = $ref['display'] ?? $ref['name'] ?? '?';
            $message = "[{$endpoint}] {$netboxField} NetBox « {$label} » (#{$ref['id']}) sans Entité Mercator — {$field} laissé inchangé (synchronisez d'abord le type {$type})";

            if (isset($this->ownershipWarned[$tag.$ref['id']])) {
                Log::debug($message);
            } else {
                $this->ownershipWarned[$tag.$ref['id']] = true;
                Log::warning($message);
            }
        }
    }

    private function describeOwnership(array &$payload, array $item, string $endpoint): void
    {
        $lines = [];

        foreach (self::OWNERSHIP_FIELDS as [$netboxField]) {
            $label = trim((string) ($item[$netboxField]['display'] ?? $item[$netboxField]['name'] ?? ''));

            if ($label !== '') {
                $lines[] = '"'.e($netboxField).'" : "'.e($label).'"';
            }
        }

        if (! isset($this->ownershipWarned["endpoint|{$endpoint}"])) {
            $this->ownershipWarned["endpoint|{$endpoint}"] = true;
            Log::warning("[{$endpoint}] Mercator ne gère pas owner_id / responsible_id sur {$endpoint} : tenant et owner reportés dans la description");
        }

        if ($lines !== []) {
            $payload['description'] = implode('<br>', array_filter([$payload['description'] ?? null, ...$lines], fn ($v) => $v !== null && $v !== ''));
        }
    }
}
