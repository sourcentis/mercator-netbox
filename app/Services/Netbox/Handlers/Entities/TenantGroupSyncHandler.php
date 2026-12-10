<?php

namespace App\Services\Netbox\Handlers\Entities;

/**
 * Groupes de tenants NetBox (tenancy/tenant-groups, arborescents) → Entités {NETBOX-TENANTGROUP}.
 */
class TenantGroupSyncHandler extends EntitySyncHandler
{
    public function netboxEndpoint(): string
    {
        return 'tenancy/tenant-groups';
    }

    public function extRefsTag(): string
    {
        return '{NETBOX-TENANTGROUP}';
    }

    protected function entityType(): string
    {
        return 'Groupe de tenants NetBox';
    }

    protected function parentField(): ?string
    {
        return 'parent';
    }

    protected function parentTag(): ?string
    {
        return '{NETBOX-TENANTGROUP}';
    }

    protected function parentType(): string
    {
        return 'tenant_groups';
    }
}
