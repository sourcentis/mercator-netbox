<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers qui partagent un endpoint Mercator avec un autre modèle NetBox (ex. tenants,
 * owners et leurs groupes → entities). Les identifiants NetBox n'étant uniques que par
 * modèle, chacun utilise son propre tag ext_refs (ex. "{NETBOX-TENANT}") : sans quoi le
 * tenant 3 serait réconcilié avec l'owner 3, et le nettoyage d'un handler toucherait
 * les objets de l'autre.
 */
interface SupportsCustomExtRefsTag
{
    /**
     * Tag ext_refs de ce handler, ex. "{NETBOX-TENANT}" (défaut : "{NETBOX}").
     */
    public function extRefsTag(): string;
}
