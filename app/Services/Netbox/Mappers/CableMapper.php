<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class CableMapper
{
    use AppendsUnmappedFields;

    /**
     * Préfixes des champs d'extrémité d'un lien physique Mercator (<préfixe>_src_id,
     * <préfixe>_dest_id). Le connecteur possède les liens tagués {NETBOX} : tous ces
     * champs sont envoyés, à null sauf l'extrémité résolue, pour qu'un device qui change
     * de type (switch → serveur) ne laisse pas une ancienne extrémité en place.
     */
    public const END_FIELDS = [
        'peripheral', 'phone', 'physical_router', 'physical_security_device', 'physical_server',
        'physical_switch', 'storage_device', 'wifi_terminal', 'workstation',
        'logical_server', 'network_switch', 'router',
    ];

    /**
     * Une paire de terminaisons d'un câble NetBox (dcim/cables) → payload Mercator
     * physical-links.
     *
     * @param  array  $cable  câble NetBox
     * @param  array  $a  terminaison côté A (object_type, object : name, device…)
     * @param  array  $b  terminaison côté B
     * @param  array{field: string, id: int}  $src  extrémité Mercator du côté A
     * @param  array{field: string, id: int}  $dest  extrémité Mercator du côté B
     */
    public function map(array $cable, array $a, array $b, array $src, array $dest): array
    {
        $payload = [];
        foreach (self::END_FIELDS as $field) {
            $payload["{$field}_src_id"] = null;
            $payload["{$field}_dest_id"] = null;
        }
        $payload["{$src['field']}_src_id"] = $src['id'];
        $payload["{$dest['field']}_dest_id"] = $dest['id'];

        $color = strtolower(trim((string) ($cable['color'] ?? '')));
        $type = $cable['type'] ?? null;

        return $payload + [
            'src_port' => $this->portName($a),
            'dest_port' => $this->portName($b),
            'type' => is_string($type) && $type !== '' ? $type : null,
            'color' => preg_match('/^[0-9a-f]{6}$/', $color) ? "#{$color}" : null,
            'description' => $this->buildDescription($cable, ['type', 'color', 'a_terminations', 'b_terminations']),
        ];
    }

    private function portName(array $termination): ?string
    {
        $name = trim((string) ($termination['object']['name'] ?? $termination['object']['display'] ?? ''));

        return $name === '' ? null : $name;
    }
}
