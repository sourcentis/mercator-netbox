<?php

namespace App\Services\Netbox\Handlers\Entities;

/**
 * Owners NetBox (users/owners, NetBox ≥ 4.5) → Entités {NETBOX-OWNER}, rattachées à leur groupe. Les membres (utilisateurs, groupes d'utilisateurs) sont listés dans la description ; les utilisateurs ne sont pas synchronisés.
 */
class OwnerSyncHandler extends EntitySyncHandler
{
    public function netboxEndpoint(): string
    {
        return 'users/owners';
    }

    public function extRefsTag(): string
    {
        return '{NETBOX-OWNER}';
    }

    protected function entityType(): string
    {
        return 'Owner NetBox';
    }

    protected function parentField(): ?string
    {
        return 'group';
    }

    protected function parentTag(): ?string
    {
        return '{NETBOX-OWNERGROUP}';
    }

    protected function parentType(): string
    {
        return 'owner_groups';
    }
}
