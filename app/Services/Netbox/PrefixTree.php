<?php

namespace App\Services\Netbox;

/**
 * Arborescence des préfixes NetBox : parent de chaque préfixe = le plus long préfixe qui
 * le contient strictement, dans le même VRF (le VRF global étant un espace à part entière,
 * comme dans NetBox).
 *
 * Complexité linéaire : pour chaque préfixe, on cherche dans un index (VRF, réseau,
 * longueur) les réseaux qui le contiennent, du /len-1 au /0 — au plus 32 (IPv4) ou 128
 * (IPv6) recherches, quel que soit le nombre de préfixes.
 */
final class PrefixTree
{
    /**
     * @param  array<int, array>  $prefixes  objets NetBox (id, prefix, vrf)
     * @return array<string, string> id NetBox du préfixe → id NetBox de son parent
     */
    public static function parents(array $prefixes): array
    {
        $index = [];
        $parsed = [];

        foreach ($prefixes as $item) {
            $network = self::parse((string) ($item['prefix'] ?? ''));
            if ($network === null) {
                continue;
            }

            $vrf = (string) ($item['vrf']['id'] ?? 'global');
            [$bytes, $length] = $network;
            $parsed[(string) $item['id']] = [$vrf, $bytes, $length];
            // Doublon exact (même préfixe dans le même VRF) : le premier sert de parent.
            $index[$vrf.'|'.self::key($bytes, $length)] ??= (string) $item['id'];
        }

        $parents = [];

        foreach ($parsed as $id => [$vrf, $bytes, $length]) {
            for ($len = $length - 1; $len >= 0; $len--) {
                $candidate = $index[$vrf.'|'.self::key(self::mask($bytes, $len), $len)] ?? null;

                if ($candidate !== null && $candidate !== $id) {
                    $parents[$id] = $candidate;
                    break;
                }
            }
        }

        return $parents;
    }

    /**
     * @return array{0: string, 1: int}|null adresse réseau (octets) et longueur
     */
    private static function parse(string $prefix): ?array
    {
        if (! str_contains($prefix, '/')) {
            return null;
        }

        [$address, $length] = explode('/', $prefix, 2);
        $bytes = @inet_pton(trim($address));

        if ($bytes === false || ! ctype_digit($length) || (int) $length > strlen($bytes) * 8) {
            return null;
        }

        return [self::mask($bytes, (int) $length), (int) $length];
    }

    /** Adresse réseau : bits au-delà de $length mis à zéro. */
    private static function mask(string $bytes, int $length): string
    {
        $result = '';
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $bits = max(0, min(8, $length - $i * 8));
            $result .= chr(ord($bytes[$i]) & (0xFF << (8 - $bits)) & 0xFF);
        }

        return $result;
    }

    private static function key(string $bytes, int $length): string
    {
        return bin2hex($bytes).'/'.$length;
    }
}
