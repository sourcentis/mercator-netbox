<?php

use App\Services\Netbox\PrefixTree;

function pfx(int $id, string $prefix, ?int $vrf = null): array
{
    return ['id' => $id, 'prefix' => $prefix, 'vrf' => $vrf ? ['id' => $vrf, 'name' => "VRF{$vrf}"] : null];
}

it('retrouve le parent le plus proche dans une chaîne réelle de préfixes NetBox', function () {
    expect(PrefixTree::parents(netboxFixture('netbox_prefixes')))->toBe(['3' => '1', '60' => '3', '8' => '60']);
});

it('ne cherche le parent que dans le même VRF', function () {
    $parents = PrefixTree::parents([
        pfx(1, '10.0.0.0/8'),
        pfx(2, '10.0.0.0/8', vrf: 7),
        pfx(3, '10.1.0.0/16', vrf: 7),
        pfx(4, '10.2.0.0/16'),
    ]);

    expect($parents)->toBe(['3' => '2', '4' => '1']);
});

it('gère IPv6 sans mélanger les familles', function () {
    $parents = PrefixTree::parents([
        pfx(1, '2001:db8::/32'),
        pfx(2, '2001:db8:1::/48'),
        pfx(3, '2001:db8:1:2::/64'),
        pfx(4, '0.0.0.0/0'),
        pfx(5, '::/0'),
    ]);

    expect($parents)->toBe(['1' => '5', '2' => '1', '3' => '2']);
});

it('ignore les préfixes invalides ; deux préfixes identiques sont frères, pas parent et enfant', function () {
    $parents = PrefixTree::parents([
        pfx(1, '10.0.0.0/8'),
        pfx(2, '10.0.0.0/8'),
        pfx(3, 'pas-un-prefixe'),
        pfx(4, '10.1.0.0/33'),
        pfx(5, '10.1.0.0/16'),
    ]);

    expect($parents)->toBe(['5' => '1']);
});

it('traite un grand nombre de préfixes rapidement', function () {
    $prefixes = [pfx(1, '10.0.0.0/8')];
    for ($i = 0; $i < 20000; $i++) {
        $prefixes[] = pfx($i + 2, '10.'.intdiv($i, 256).'.'.($i % 256).'.0/24');
    }

    $start = microtime(true);
    $parents = PrefixTree::parents($prefixes);

    expect($parents)->toHaveCount(20000)
        ->and(microtime(true) - $start)->toBeLessThan(2.0);
});
