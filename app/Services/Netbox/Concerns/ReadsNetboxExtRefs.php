<?php

namespace App\Services\Netbox\Concerns;

trait ReadsNetboxExtRefs
{
    /**
     * Identifiant NetBox porté par ext_refs pour un tag donné ("{NETBOX}17" → "17"), ou
     * null. Les références sont comparées en entier : "{NETBOX-TENANT}17" ne correspond
     * pas au tag "{NETBOX}".
     */
    public function extractNetboxId(?string $extRefs, string $tag = '{NETBOX}'): ?string
    {
        foreach (explode('|', (string) $extRefs) as $ref) {
            $ref = trim($ref);

            if (str_starts_with($ref, $tag) && ctype_digit($id = substr($ref, strlen($tag)))) {
                return (string) (int) $id;
            }
        }

        return null;
    }

    /**
     * ext_refs à envoyer : références des autres sources (et des autres tags NetBox)
     * préservées dans leur ordre ; une référence existante de ce tag est remplacée à sa
     * place, sinon "<tag><id>" est ajouté à la fin. Garder la place est nécessaire : deux
     * handlers partageant un objet (tenant et owner homonymes) se renverraient sinon
     * l'ordre des tags à chaque run.
     */
    protected function withNetboxRef(?string $existing, string $tag, string $netboxId): string
    {
        $refs = [];
        $placed = false;

        foreach (explode('|', (string) $existing) as $ref) {
            $ref = trim($ref);

            if ($ref === '') {
                continue;
            }

            if (str_starts_with($ref, $tag) && ctype_digit(substr($ref, strlen($tag)))) {
                if (! $placed) {
                    $refs[] = $tag.$netboxId;
                    $placed = true;
                }

                continue;
            }

            $refs[] = $ref;
        }

        if (! $placed) {
            $refs[] = $tag.$netboxId;
        }

        return implode('|', $refs);
    }

    /**
     * Objets Mercator tagués {NETBOX}<id>, indexés par identifiant NetBox.
     *
     * @return array<string, array>
     */
    protected function indexByNetboxId(array $mercatorItems, string $tag = '{NETBOX}'): array
    {
        $index = [];
        foreach ($mercatorItems as $item) {
            if (($id = $this->extractNetboxId($item['ext_refs'] ?? null, $tag)) !== null) {
                $index[$id] = $item;
            }
        }

        return $index;
    }
}
