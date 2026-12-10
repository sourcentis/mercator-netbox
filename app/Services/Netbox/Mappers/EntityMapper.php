<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Netbox\Mappers\Concerns\WarnsUnresolvedReferences;

class EntityMapper
{
    use AppendsUnmappedFields;
    use WarnsUnresolvedReferences;

    /**
     * Tenant, groupe de tenants, owner ou groupe d'owners NetBox → payload Mercator entities.
     *
     * - name             ← nom ;
     * - type             ← libellé du modèle NetBox (« Tenant NetBox »…) ;
     * - parent_entity_id ← groupe (ou groupe parent), Entité taguée $parentTag ; un groupe
     *                      absent de Mercator laisse la valeur Mercator inchangée ;
     * - owner NetBox du tenant / du groupe (une Entité n'a pas de owner_id), membres d'un
     *   owner (utilisateurs, groupes d'utilisateurs), custom fields… → description.
     *
     * @param  string  $type  libellé du type d'Entité
     * @param  string|null  $parentField  champ NetBox du parent (parent, group) ou null
     * @param  string|null  $parentTag  tag ext_refs de l'Entité parente
     * @param  string  $parentType  type à synchroniser d'abord pour résoudre le parent
     */
    public function map(array $item, array $context, string $type, ?string $parentField, ?string $parentTag, string $parentType): array
    {
        $payload = [
            'name' => $item['name'],
            'type' => $type,
        ];

        if ($parentField !== null) {
            $parent = $item[$parentField] ?? null;

            if (! isset($parent['id'])) {
                $payload['parent_entity_id'] = null;
            } elseif (($id = $context['refs']['entities'][$parentTag][(string) $parent['id']] ?? null) !== null) {
                $payload['parent_entity_id'] = $id;
            } else {
                $this->warnUnresolved('groupe', $parent, $parentType, $context);
            }
        }

        $description = $this->buildDescription($item, array_filter([$parentField]));
        $owner = $this->netboxValue($item['owner'] ?? null);

        if ($owner !== null) {
            $description = implode('<br>', array_filter([$description, '"owner" : "'.e($owner).'"']));
        }

        return $payload + ['description' => $description];
    }
}
