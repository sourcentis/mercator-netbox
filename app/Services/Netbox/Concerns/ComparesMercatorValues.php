<?php

namespace App\Services\Netbox\Concerns;

trait ComparesMercatorValues
{
    /**
     * Le payload ne changerait rien à l'objet Mercator : la mise à jour est évitée
     * (moins d'écritures, de journal d'audit Mercator et de risque de 429). Une clé
     * absente de l'objet Mercator (relation…) compte comme une modification.
     *
     * Les valeurs sont comparées par leur texte (cf. comparableText()) : Mercator passe
     * les champs riches dans HTMLPurifier (description enveloppée dans <p>…</p>) et
     * retire les balises des autres champs, si bien que la valeur relue ne serait
     * jamais identique à celle envoyée.
     */
    protected function isUnchanged(array $existing, array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (! array_key_exists($key, $existing) || is_array($value) || is_array($existing[$key])) {
                return false;
            }

            if ($this->comparableText($value) !== $this->comparableText($existing[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Texte d'une valeur, indépendant du balisage : null ≡ "", booléens en 1 / 0, sauts de
     * ligne (<br>, fin de paragraphe) en \n, balises retirées, entités décodées, espaces
     * réduits.
     */
    protected function comparableText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = preg_replace(['~<br\s*/?>~i', '~</p>\s*<p[^>]*>~i'], "\n", (string) $value);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace(['~[ \t\x{00A0}]+~u', '~\s*\n\s*~'], [' ', "\n"], $text));
    }
}
