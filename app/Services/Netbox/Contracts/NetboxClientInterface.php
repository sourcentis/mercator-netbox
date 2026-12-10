<?php

namespace App\Services\Netbox\Contracts;

/**
 * Client REST NetBox en LECTURE SEULE : aucune méthode d'écriture n'est exposée
 * (la synchronisation est unidirectionnelle NetBox → Mercator).
 */
interface NetboxClientInterface
{
    /**
     * GET /api/status/ : vérifie l'URL et le jeton, et renvoie l'état de NetBox
     * (clé "netbox-version" notamment). Lève une RuntimeException explicite sinon.
     */
    public function status(): array;

    /**
     * Collection complète d'un endpoint (ex. "dcim/sites"), toutes pages confondues.
     * $params : filtres NetBox passés en query string (status, site, tenant, tag…) ;
     * une valeur tableau est envoyée comme paramètre répété (?status=a&status=b).
     *
     * Le résultat est mémorisé pour la durée du run (même endpoint et mêmes
     * paramètres ⇒ aucune nouvelle requête), cf. flush().
     *
     * @return list<array<string, mixed>>
     */
    public function getAll(string $endpoint, array $params = []): array;

    /**
     * Vide le cache des collections (tests, ou runs successifs dans un même process).
     */
    public function flush(): void;
}
