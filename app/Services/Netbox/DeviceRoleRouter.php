<?php

namespace App\Services\Netbox;

use Illuminate\Support\Facades\Log;

/**
 * Routage des devices NetBox vers les types Mercator selon leur rôle
 * (NETBOX_DEVICE_ROLES_<TYPE>, cf. config netbox.device_roles).
 *
 * Un rôle est reconnu par son slug ou son nom, insensible à la casse. Un rôle ne peut
 * être routé que vers un seul type (cf. conflicts(), vérifié au démarrage de la
 * commande). Les devices dont le rôle n'est routé nulle part sont ignorés et comptés
 * (reportUnrouted()). Une instance par run (singleton).
 */
class DeviceRoleRouter
{
    /** @var array<string, string> id NetBox → rôle, devices vus sans routage pendant ce run */
    private array $unrouted = [];

    /**
     * @param  array<string, array<int, string>>  $routes  type (SyncPlan) → rôles, en minuscules
     */
    public function __construct(private readonly array $routes) {}

    public static function fromConfig(): self
    {
        $routes = [];
        foreach (SyncPlan::DEVICE_TYPES as $type) {
            $routes[$type] = array_values(array_unique(array_map(
                fn ($role) => mb_strtolower(trim((string) $role)),
                (array) config("netbox.device_roles.{$type}", [])
            )));
        }

        return new self($routes);
    }

    /**
     * @return array<int, string>
     */
    public function rolesFor(string $type): array
    {
        return $this->routes[$type] ?? [];
    }

    /**
     * Rôles routés vers plusieurs types (erreur de configuration).
     *
     * @return array<string, array<int, string>> rôle → types
     */
    public function conflicts(): array
    {
        $types = [];
        foreach ($this->routes as $type => $roles) {
            foreach ($roles as $role) {
                $types[$role][] = $type;
            }
        }

        return array_filter($types, fn ($list) => count($list) > 1);
    }

    /**
     * Type Mercator d'un device, ou null si son rôle n'est routé nulle part.
     */
    public function typeFor(array $device): ?string
    {
        $keys = array_filter([
            mb_strtolower((string) ($device['role']['slug'] ?? '')),
            mb_strtolower((string) ($device['role']['name'] ?? '')),
        ]);

        foreach ($this->routes as $type => $roles) {
            if (array_intersect($keys, $roles) !== []) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Le device est-il routé vers $type ? Un device sans routage est mémorisé pour
     * reportUnrouted().
     */
    public function routes(array $device, string $type): bool
    {
        $routed = $this->typeFor($device);

        if ($routed === null && isset($device['id'])) {
            $this->unrouted[(string) $device['id']] = (string) ($device['role']['slug'] ?? $device['role']['name'] ?? '(sans rôle)');
        }

        return $routed === $type;
    }

    /**
     * Journalise (une fois par run) les devices ignorés faute de routage, par rôle.
     */
    public function reportUnrouted(): void
    {
        if ($this->unrouted === []) {
            return;
        }

        $byRole = array_count_values($this->unrouted);
        ksort($byRole);
        $detail = implode(', ', array_map(fn ($role, $count) => "{$role} ({$count})", array_keys($byRole), $byRole));

        Log::info('[devices] '.count($this->unrouted)." device(s) sans routage, ignoré(s) — rôles : {$detail}. Routez-les avec NETBOX_DEVICE_ROLES_<TYPE>.");

        $this->unrouted = [];
    }
}
