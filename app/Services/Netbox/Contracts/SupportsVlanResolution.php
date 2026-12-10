<?php

namespace App\Services\Netbox\Contracts;

/**
 * Marqueur des handlers dont le mapper résout un vlan_id Mercator (VLAN NetBox → VLAN
 * tagué {NETBOX}<id>). NetboxSyncService ne charge l'index des VLAN Mercator que pour eux.
 */
interface SupportsVlanResolution {}
