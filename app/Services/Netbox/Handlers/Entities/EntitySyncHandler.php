<?php

namespace App\Services\Netbox\Handlers\Entities;

use App\Services\Netbox\Contracts\ReportsOrphans;
use App\Services\Netbox\Contracts\SupportsCustomExtRefsTag;
use App\Services\Netbox\Contracts\SyncHandler;
use App\Services\Netbox\Contracts\YieldsSharedRecords;
use App\Services\Netbox\Mappers\EntityMapper;
use App\Services\Netbox\SyncFilters;

/**
 * Tenants, owners et leurs groupes NetBox → Entités Mercator.
 *
 * Quatre modèles NetBox alimentent l'endpoint entities, chacun avec son tag (les
 * identifiants NetBox ne sont uniques que par modèle). Les noms d'Entités étant uniques
 * par périmètre, un tenant et un owner homonymes partagent la même Entité, qui cumule les
 * deux tags ; le modèle le plus prioritaire (ordre de PRIORITY) en garde le type, la
 * description et le parent. Une Entité n'est jamais supprimée ni renommée [OLD].
 */
abstract class EntitySyncHandler implements ReportsOrphans, SupportsCustomExtRefsTag, SyncHandler, YieldsSharedRecords
{
    /** Tags par priorité décroissante (ordre de synchronisation). */
    private const PRIORITY = ['{NETBOX-TENANTGROUP}', '{NETBOX-TENANT}', '{NETBOX-OWNERGROUP}', '{NETBOX-OWNER}'];

    public function __construct(protected readonly EntityMapper $mapper) {}

    /** Libellé du type d'Entité Mercator. */
    abstract protected function entityType(): string;

    /** Champ NetBox du groupe parent, ou null. */
    protected function parentField(): ?string
    {
        return null;
    }

    /** Tag et type NetBox du groupe parent. */
    protected function parentTag(): ?string
    {
        return null;
    }

    protected function parentType(): string
    {
        return '';
    }

    public function mercatorEndpoint(): string
    {
        return 'entities';
    }

    public function netboxQueryParams(): array
    {
        return [];
    }

    public function netboxStatusFamily(): ?string
    {
        return null;
    }

    public function netboxScopeParams(SyncFilters $filters): array
    {
        return [];
    }

    public function processOrphans(): bool
    {
        return false;
    }

    public function filterItem(array $item): bool
    {
        return true;
    }

    public function yieldsTo(): array
    {
        return array_slice(self::PRIORITY, 0, (int) array_search($this->extRefsTag(), self::PRIORITY, true));
    }

    public function yieldedFields(): array
    {
        return ['type', 'description', 'parent_entity_id'];
    }

    public function map(array $item, array $context): array
    {
        return $this->mapper->map($item, $context, $this->entityType(), $this->parentField(), $this->parentTag(), $this->parentType());
    }
}
