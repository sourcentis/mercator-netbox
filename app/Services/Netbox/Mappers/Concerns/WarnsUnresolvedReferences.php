<?php

namespace App\Services\Netbox\Mappers\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * Référence NetBox sans objet Mercator correspondant : warning une seule fois par
 * référence et par run (debug ensuite), préfixé par l'endpoint en cours.
 */
trait WarnsUnresolvedReferences
{
    /** @var array<string, true> références déjà signalées */
    private array $unresolvedWarned = [];

    private function warnUnresolved(string $kind, array $ref, string $type, array $context): void
    {
        $key = $kind.'|'.$ref['id'];
        $label = $ref['display'] ?? $ref['name'] ?? '?';
        $endpoint = $context['endpoint'] ?? $type;
        $message = "[{$endpoint}] {$kind} NetBox « {$label} » (#{$ref['id']}) introuvable dans Mercator — référence laissée vide (synchronisez d'abord le type {$type})";

        if (isset($this->unresolvedWarned[$key])) {
            Log::debug($message);

            return;
        }

        $this->unresolvedWarned[$key] = true;
        Log::warning($message);
    }
}
