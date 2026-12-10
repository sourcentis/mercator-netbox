<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers dont les objets Mercator ne sont jamais supprimés ni renommés (Entités : elles
 * peuvent être référencées par d'autres objets). Un objet tagué dont la source a disparu
 * de NetBox est seulement signalé en warning, quel que soit NETBOX_ORPHANS.
 */
interface ReportsOrphans {}
