<?php

namespace Tests\Support;

use App\Services\Netbox\Contracts\NetboxClientInterface;

/**
 * NetBox en mémoire : endpoint → objets, ou endpoint → callable(params) pour simuler
 * un filtrage côté serveur. Enregistre chaque appel getAll() (endpoint, paramètres).
 */
class FakeNetboxClient implements NetboxClientInterface
{
    /** @var array<int, array{0: string, 1: array}> */
    public array $calls = [];

    /**
     * @param  array<string, array|callable>  $responses
     */
    public function __construct(private readonly array $responses = []) {}

    public function status(): array
    {
        return ['netbox-version' => '4.7.6'];
    }

    public function getAll(string $endpoint, array $params = []): array
    {
        $this->calls[] = [$endpoint, $params];
        $response = $this->responses[$endpoint] ?? [];

        return is_callable($response) ? $response($params) : $response;
    }

    public function flush(): void {}
}
