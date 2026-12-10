<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers dont plusieurs objets NetBox distincts peuvent porter le même nom (locations
 * uniques par site, racks par location, devices par site et tenant…), alors que Mercator
 * exige un nom unique par périmètre. Repris de mercator-glpi :
 *
 *  - un enregistrement Mercator par objet NetBox (jamais de fusion des homonymes) ;
 *  - TOUS les homonymes d'un groupe sont suffixés par un libellé lisible, ex.
 *    "Comms closet (dm-akron)", choisi parmi homonymLabels(), puis "#<id NetBox>" en
 *    dernier recours ; le résultat ne dépend pas de l'ordre de traitement ;
 *  - le repli par nom ne vise que des enregistrements Mercator sans tag de ce handler.
 *
 * Avec un filtre de périmètre (--site…), les groupes d'homonymes sont calculés sur
 * l'ensemble des objets NetBox (hors filtre) : un objet garde le même nom Mercator
 * qu'il soit synchronisé seul ou avec les autres.
 */
interface DisambiguatesHomonymNames
{
    /**
     * Libellés candidats, du plus lisible au plus précis ; le premier niveau qui
     * distingue tous les homonymes du groupe est retenu. Valeurs vides ignorées.
     *
     * @return array<int, string|null>
     */
    public function homonymLabels(array $item): array;
}
