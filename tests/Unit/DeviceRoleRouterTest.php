<?php

use App\Services\Netbox\DeviceRoleRouter;

function router(array $routes = []): DeviceRoleRouter
{
    return new DeviceRoleRouter($routes + ['physical_switches' => ['access-switch', 'core switch'], 'peripherals' => ['patch-panel']]);
}

it('route un device par slug ou par nom de rôle, sans tenir compte de la casse', function (array $role, ?string $type) {
    expect(router()->typeFor(['id' => 1, 'role' => $role]))->toBe($type);
})->with([
    'slug' => [['slug' => 'access-switch', 'name' => 'Access Switch'], 'physical_switches'],
    'nom' => [['slug' => 'cs', 'name' => 'Core Switch'], 'physical_switches'],
    'autre type' => [['slug' => 'patch-panel', 'name' => 'Patch Panel'], 'peripherals'],
    'non routé' => [['slug' => 'tor-switch', 'name' => 'ToR Switch'], null],
]);

it('lit les rôles depuis la configuration', function () {
    config(['netbox.device_roles.physical_servers' => ['Server', ' hypervisor ']]);

    expect(DeviceRoleRouter::fromConfig()->rolesFor('physical_servers'))->toBe(['server', 'hypervisor'])
        ->and(DeviceRoleRouter::fromConfig()->rolesFor('workstations'))->toBe([]);
});

it('détecte un rôle routé vers plusieurs types', function () {
    expect(router(['physical_servers' => ['patch-panel']])->conflicts())->toBe(['patch-panel' => ['physical_servers', 'peripherals']])
        ->and(router()->conflicts())->toBe([]);
});

it('compte une seule fois par run les devices sans routage, par rôle', function () {
    $logs = captureLogs();
    $router = router();
    $tor = ['id' => 98, 'role' => ['slug' => 'tor-switch']];

    foreach (['physical_switches', 'peripherals'] as $type) {
        $router->routes($tor, $type);
        $router->routes(['id' => 99, 'role' => ['slug' => 'tor-switch']], $type);
        $router->routes(['id' => 106, 'role' => ['slug' => 'application-server']], $type);
        $router->routes(['id' => 1, 'role' => ['slug' => 'access-switch']], $type);
    }
    $router->reportUnrouted();
    $router->reportUnrouted();

    expect($logs->pluck('message')->all())->toBe([
        '[devices] 3 device(s) sans routage, ignoré(s) — rôles : application-server (1), tor-switch (2). Routez-les avec NETBOX_DEVICE_ROLES_<TYPE>.',
    ]);
});
