<?php

namespace App\Services\Netbox\Mappers;

use App\Services\Netbox\Mappers\Concerns\AppendsUnmappedFields;

class VirtualMachineMapper
{
    use AppendsUnmappedFields;

    /**
     * Machine virtuelle NetBox (virtualization/virtual-machines) → payload Mercator
     * logical-servers.
     *
     * - type             ← rôle ;
     * - operating_system ← plateforme ;
     * - address_ip       ← IP primaires, sans longueur de préfixe ;
     * - cpu              ← vCPU (« 4 », « 0.5 ») ;
     * - memory           ← mémoire, Mo NetBox → Go Mercator (1 Go = 1024 Mo) ;
     * - disk             ← disque, Mo NetBox → Go Mercator (entier, 1 Go = 1000 Mo,
     *                      comme l'affichage NetBox) ;
     * - active           ← statut NetBox « active ».
     * Cluster, hôte, site, tenant… vont dans la description ; les liens vers le cluster
     * et le serveur physique hôte sont posés par VmLinkSyncService.
     */
    public function map(array $item, array $context): array
    {
        return [
            'name' => $item['name'],
            'type' => $this->text($item['role']['name'] ?? null),
            'operating_system' => $this->text($item['platform']['name'] ?? null),
            'address_ip' => $this->addresses($item),
            'cpu' => $this->number($item['vcpus'] ?? null),
            'memory' => $this->gigabytes($item['memory'] ?? null, 1024),
            'disk' => ($disk = $this->gigabytes($item['disk'] ?? null, 1000, 0)) === null ? null : (int) $disk,
            'active' => ($item['status']['value'] ?? null) === 'active',
            'description' => $this->buildDescription($item, [
                'role', 'platform', 'primary_ip', 'primary_ip4', 'primary_ip6', 'vcpus', 'memory', 'disk',
            ]),
        ];
    }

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

    /** « 4.00 » → « 4 », « 0.50 » → « 0.5 ». */
    private function number(mixed $value): ?string
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    private function gigabytes(mixed $megabytes, int $base, int $precision = 1): ?string
    {
        if (! is_numeric($megabytes) || (float) $megabytes <= 0) {
            return null;
        }

        return $this->number(max(round((float) $megabytes / $base, $precision), $precision === 0 ? 1 : 0.1));
    }

    private function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
