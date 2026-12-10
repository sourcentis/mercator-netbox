<?php

namespace App\Services\Netbox\Contracts;

/**
 * Handlers alimentant un endpoint partagé (Entités) dont un objet Mercator peut être
 * réconcilié par plusieurs modèles NetBox (un tenant et un owner homonymes → une seule
 * Entité, qui cumule les deux tags).
 *
 * Quand l'objet Mercator porte déjà le tag d'un modèle prioritaire, ce handler n'ajoute
 * que son tag : il garde le nom existant et n'envoie pas les champs cédés. Sans cela, les
 * deux handlers réécriraient tour à tour type, description et parent à chaque run.
 */
interface YieldsSharedRecords
{
    /** @return list<string> tags ext_refs prioritaires, ex. ["{NETBOX-TENANT}"] */
    public function yieldsTo(): array;

    /** @return list<string> champs du payload cédés au modèle prioritaire */
    public function yieldedFields(): array;
}
