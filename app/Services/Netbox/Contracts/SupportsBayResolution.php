<?php

namespace App\Services\Netbox\Contracts;

/**
 * Marqueur des handlers dont le mapper résout un bay_id Mercator (rack NetBox → baie
 * taguée {NETBOX}<rack.id>). Opt-in : NetboxSyncService ne charge alors l'index des
 * baies Mercator que pour ces handlers.
 */
interface SupportsBayResolution {}
