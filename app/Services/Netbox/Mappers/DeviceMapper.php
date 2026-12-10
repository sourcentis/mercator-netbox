<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Netbox\Mappers\Concerns\ResolvesLocation;
use InvalidArgumentException;

/**
 * Device NetBox (dcim/devices) → payload d'un des neuf endpoints Mercator d'équipements.
 *
 * Champs communs :
 *  - name        ← name, à défaut display NetBox (device sans nom : « Panduit 48-Port
 *                  Patch Panel (74) », membre de virtual chassis : « r105-torsw:1 ») ;
 *  - type        ← rôle du device ;
 *  - fabricant / modèle ← device_type (manufacturer / model, ou vendor / product) ;
 *  - serial_number ← serial ;
 *  - site_id, building_id (location, même site), bay_id (rack) selon l'endpoint.
 * Selon l'endpoint : address_ip ← primary_ip4 / primary_ip6 (sans longueur de préfixe),
 * operating_system ← platform. Le reste va dans la description.
 */
class DeviceMapper
{
    use AppendsUnmappedFields;
    use ResolvesLocation;

    /**
     * Champs Mercator disponibles par endpoint (modèles Mercator, cf. $fillable) :
     *  bay    : bay_id ;
     *  ip     : address_ip ;
     *  vendor : vendor / product au lieu de manufacturer / model ;
     *  os     : operating_system.
     */
    public const PROFILES = [
        'physical-switches' => ['bay' => true, 'ip' => false, 'vendor' => false, 'os' => false],
        'physical-routers' => ['bay' => true, 'ip' => false, 'vendor' => false, 'os' => false],
        'physical-security-devices' => ['bay' => true, 'ip' => true, 'vendor' => false, 'os' => false],
        'physical-servers' => ['bay' => true, 'ip' => true, 'vendor' => false, 'os' => true],
        'storage-devices' => ['bay' => true, 'ip' => true, 'vendor' => false, 'os' => false],
        'wifi-terminals' => ['bay' => false, 'ip' => true, 'vendor' => true, 'os' => false],
        'peripherals' => ['bay' => true, 'ip' => true, 'vendor' => true, 'os' => false],
        'phones' => ['bay' => false, 'ip' => true, 'vendor' => false, 'os' => false],
        'workstations' => ['bay' => false, 'ip' => true, 'vendor' => false, 'os' => true],
    ];

    public function map(array $item, array $context, string $endpoint): array
    {
        $profile = self::PROFILES[$endpoint] ?? throw new InvalidArgumentException("Endpoint d'équipement inconnu : {$endpoint}");

        $siteId = $this->resolveSiteId($item['site'] ?? null, $context);
        $building = $this->resolveBuilding($item['location'] ?? null, $siteId, $context);
        [$manufacturerKey, $modelKey] = $profile['vendor'] ? ['vendor', 'product'] : ['manufacturer', 'model'];

        $payload = [
            'name' => $this->deviceName($item),
            'type' => $this->text($item['role']['name'] ?? null),
            $manufacturerKey => $this->text($item['device_type']['manufacturer']['name'] ?? null),
            $modelKey => $this->text($item['device_type']['model'] ?? null),
            'serial_number' => $this->text($item['serial'] ?? null),
            'site_id' => $siteId,
            'building_id' => $building['id'] ?? null,
        ];

        $mapped = ['role', 'device_type', 'serial', 'site', 'location', 'primary_ip'];

        if ($profile['bay']) {
            $payload['bay_id'] = $this->resolveBayId($item['rack'] ?? null, $context);
            $mapped[] = 'rack';
        }

        if ($profile['ip']) {
            $payload['address_ip'] = $this->addresses($item);
            array_push($mapped, 'primary_ip4', 'primary_ip6');
        }

        if ($profile['os']) {
            $payload['operating_system'] = $this->text($item['platform']['name'] ?? null);
            $mapped[] = 'platform';
        }

        $payload['description'] = $this->buildDescription($item, $mapped);

        return $payload;
    }

    private function deviceName(array $item): ?string
    {
        foreach ([$item['name'] ?? null, $item['display'] ?? null] as $candidate) {
            if (($text = $this->text($candidate)) !== null) {
                return $text;
            }
        }

        $model = $this->text($item['device_type']['model'] ?? null) ?? 'Device';

        return "{$model} #{$item['id']}";
    }

    /**
     * Adresses IP primaires, sans longueur de préfixe : "10.0.0.1, 2001:db8::1".
     */
    private function addresses(array $item): ?string
    {
        $ips = [];
        foreach (['primary_ip4', 'primary_ip6'] as $key) {
            $address = $item[$key]['address'] ?? null;
            if (is_string($address) && $address !== '') {
                $ips[] = explode('/', $address)[0];
            }
        }

        return $ips === [] ? null : implode(', ', $ips);
    }

    private function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
