<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

// ── Fixtures centralisées ─────────────────────────────────────────────────────
// Réponses réelles de NetBox 4.7.6 (jeu netbox-demo-data), capturées sur le stack
// docker-compose.netbox.yml. Définies ici pour éviter toute redéclaration entre
// fichiers de test.

/**
 * Contenu JSON décodé de tests/Fixtures/<name>.json.
 */
function netboxFixture(string $name): array
{
    return json_decode(file_get_contents(__DIR__."/Fixtures/{$name}.json"), true);
}

/**
 * Collecte les messages journalisés pendant le test (niveau, message, contexte).
 *
 * @return Collection<int, MessageLogged>
 */
function captureLogs(): Collection
{
    $logs = collect();
    Event::listen(
        MessageLogged::class,
        fn ($event) => $logs->push($event)
    );

    return $logs;
}
