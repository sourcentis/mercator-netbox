<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers dont le repli par nom (objet Mercator pas encore tagué) doit être restreint,
 * ex. une location NetBox n'est rapprochée d'un bâtiment Mercator de même nom que s'il
 * est dans le même site (les noms de locations ne sont uniques que par site).
 */
interface RestrictsNameFallback
{
    /**
     * @param  array  $mercatorItem  enregistrement Mercator candidat
     * @param  array  $payload  payload calculé pour l'objet NetBox
     */
    public function acceptsNameFallback(array $mercatorItem, array $payload): bool;
}
