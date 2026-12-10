<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers qui calculent, avant le mapping, des données dépendant de l'ensemble des
 * objets NetBox du type (ex. préfixe parent de chaque préfixe). Le résultat est fusionné
 * dans le contexte passé à map().
 */
interface PreparesContext
{
    /**
     * @param  array<int, array>  $population  objets NetBox du type retenus par les filtres de
     *                                         statut et du handler, hors filtres de périmètre
     */
    public function prepareContext(array $population): array;
}
