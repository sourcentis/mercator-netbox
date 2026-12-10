<?php

namespace App\Services\Netbox\Mappers\Concerns;

trait AppendsUnmappedFields
{
    /**
     * Champs NetBox jamais reportés dans la description : métadonnées, identifiants,
     * champs portés nativement par tous les mappers (name, description, comments), tenant
     * et owner (owner_id / responsible_id, ou description sur un Mercator ancien : cf.
     * AppliesOwnership) et données volumineuses sans intérêt pour la cartographie.
     */
    private static array $netboxSkipAlways = [
        'id', 'url', 'display_url', 'display', 'name', 'slug',
        'description', 'comments', 'tenant', 'owner',
        'created', 'last_updated',
        'config_context', 'local_context_data',
    ];

    /**
     * Construit la description Mercator, comme mercator-glpi :
     *
     *   description NetBox<br>commentaires NetBox<br>"champ" : "valeur"<br>…
     *
     * Les champs NetBox sans champ Mercator dédié sont sérialisés un par ligne :
     * objets imbriqués réduits à leur libellé (label d'un choix, display / name d'un
     * objet), listes jointes par des virgules (tags…), custom fields non vides un par
     * ligne. Champs vides, false, 0, compteurs (*_count) et champs internes (_depth…)
     * ignorés. L'identifiant NetBox n'y figure jamais (il est dans ext_refs).
     *
     * @param  array  $item  objet NetBox brut
     * @param  array  $mappedFields  clés NetBox déjà portées par un champ Mercator dédié
     */
    protected function buildDescription(array $item, array $mappedFields = []): ?string
    {
        $base = array_values(array_filter(
            [trim((string) ($item['description'] ?? '')), trim((string) ($item['comments'] ?? ''))],
            fn ($v) => $v !== ''
        ));

        $skip = array_merge(self::$netboxSkipAlways, $mappedFields);
        $extras = [];

        foreach ($item as $key => $value) {
            $key = (string) $key;

            if (in_array($key, $skip, true) || str_starts_with($key, '_') || str_ends_with($key, '_count')) {
                continue;
            }

            if ($key === 'custom_fields') {
                foreach (is_array($value) ? $value : [] as $cfName => $cfValue) {
                    $this->appendField($extras, (string) $cfName, $cfValue);
                }

                continue;
            }

            $this->appendField($extras, $key, $value);
        }

        $description = implode('<br>', [...$base, ...$extras]);

        return $description === '' ? null : $description;
    }

    /**
     * Valeur lisible d'un champ NetBox, ou null si elle est vide.
     */
    protected function netboxValue(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === false || $value === 0 || $value === []) {
            return null;
        }

        if ($value === true) {
            return 'oui';
        }

        if (is_scalar($value)) {
            $value = trim((string) $value);

            return $value === '' ? null : $value;
        }

        if (! is_array($value)) {
            return null;
        }

        if (array_is_list($value)) {
            $parts = array_values(array_filter(array_map(fn ($v) => $this->netboxValue($v), $value), fn ($v) => $v !== null));

            return $parts === [] ? null : implode(', ', $parts);
        }

        // Choix NetBox {value, label} ; objet imbriqué (forme « brief ») {id, display, name…}
        foreach (['label', 'display', 'name', 'value'] as $key) {
            if (isset($value[$key]) && is_scalar($value[$key]) && trim((string) $value[$key]) !== '') {
                return trim((string) $value[$key]);
            }
        }

        return null;
    }

    private function appendField(array &$extras, string $key, mixed $value): void
    {
        $text = $this->netboxValue($value);

        if ($text !== null) {
            $extras[] = '"'.e($key).'" : "'.e($text).'"';
        }
    }
}
