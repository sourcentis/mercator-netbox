<?php

namespace App\Services\Netbox\Contracts;

/**
 * Marqueur des handlers dont le mapper résout un network_id Mercator (VRF NetBox → réseau
 * tagué {NETBOX}<id>). NetboxSyncService ne charge l'index des réseaux que pour eux.
 */
interface SupportsNetworkResolution {}
