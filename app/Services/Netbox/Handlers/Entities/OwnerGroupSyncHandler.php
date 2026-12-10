<?php

namespace App\Services\Netbox\Handlers\Entities;

/**
 * Groupes d'owners NetBox (users/owner-groups, NetBox ≥ 4.5, non arborescents) → Entités {NETBOX-OWNERGROUP}.
 */
class OwnerGroupSyncHandler extends EntitySyncHandler
{
    public function netboxEndpoint(): string
    {
        return 'users/owner-groups';
    }

    public function extRefsTag(): string
    {
        return '{NETBOX-OWNERGROUP}';
    }

    protected function entityType(): string
    {
        return "Groupe d'owners NetBox";
    }
}
