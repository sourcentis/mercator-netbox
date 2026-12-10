<?php

namespace App\Services\Netbox\Handlers\Concerns;

use App\Services\Netbox\SyncFilters;

/**
 * Filtres de périmètre des objets rattachés à un site NetBox (locations, racks,
 * devices…) : ?site=<slug>, ?tenant=<slug>, ?tag=<slug>.
 */
trait AppliesSiteScope
{
    public function netboxScopeParams(SyncFilters $filters): array
    {
        return array_filter([
            'site' => $filters->sites,
            'tenant' => $filters->tenants,
            'tag' => $filters->tags,
        ]);
    }
}
