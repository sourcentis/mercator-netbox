<?php

namespace App\Services\Netbox\Contracts;

use App\Services\Netbox\SyncFilters;

interface SyncHandler
{
    /**
     * Endpoint NetBox source, ex. "dcim/sites", "virtualization/virtual-machines".
     */
    public function netboxEndpoint(): string;

    /**
     * Endpoint Mercator cible, ex. "sites", "buildings", "physical-switches".
     */
    public function mercatorEndpoint(): string;

    /**
     * Paramètres de requête NetBox propres au type (hors filtres de statut et de
     * périmètre, ajoutés par NetboxSyncService).
     */
    public function netboxQueryParams(): array;

    /**
     * Famille de statuts NetBox du type (clé de netbox.allowed_statuses : "default",
     * "devices", "vms", "prefixes", "vlans"), ou null si l'objet NetBox n'a pas de statut.
     */
    public function netboxStatusFamily(): ?string;

    /**
     * Traduction des filtres de périmètre (--site, --tenant, NETBOX_TAGS) en paramètres
     * de requête NetBox pour ce type, ex. ['site' => ['paris'], 'tag' => ['prod']].
     * Un filtre sans équivalent pour ce type est omis (il ne s'applique pas).
     */
    public function netboxScopeParams(SyncFilters $filters): array;

    /**
     * Mappe un objet NetBox vers un payload Mercator (sans ext_refs ni perimeter_id,
     * ajoutés par NetboxSyncService).
     *
     * @param  array  $item  objet NetBox brut
     * @param  array  $context  index de résolution (refs…), cf. NetboxSyncService
     */
    public function map(array $item, array $context): array;

    /**
     * Les objets Mercator de ce type dont la source NetBox a disparu sont-ils
     * nettoyés (supprimés ou marqués [OLD], selon NETBOX_ORPHANS) ?
     */
    public function processOrphans(): bool;

    /**
     * Filtre individuel appliqué après lecture NetBox, avant mapping (ex. routage des
     * devices par rôle). true pour inclure l'objet.
     */
    public function filterItem(array $item): bool;
}
