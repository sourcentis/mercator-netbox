<?php

namespace App\Services\Netbox\Handlers\Entities;

use App\Services\Netbox\SyncFilters;

/**
 * Tenants NetBox (tenancy/tenants) → Entités {NETBOX-TENANT}, rattachées à leur groupe. --tenant et NETBOX_TAGS filtrent les tenants eux-mêmes.
 */
class TenantSyncHandler extends EntitySyncHandler
{
    public function netboxEndpoint(): string
    {
        return 'tenancy/tenants';
    }

    public function extRefsTag(): string
    {
        return '{NETBOX-TENANT}';
    }

    protected function entityType(): string
    {
        return 'Tenant NetBox';
    }

    protected function parentField(): ?string
    {
        return 'group';
    }

    protected function parentTag(): ?string
    {
        return '{NETBOX-TENANTGROUP}';
    }

    protected function parentType(): string
    {
        return 'tenant_groups';
    }

    public function netboxScopeParams(SyncFilters $filters): array
    {
        return array_filter(['slug' => $filters->tenants, 'tag' => $filters->tags]);
    }
}
