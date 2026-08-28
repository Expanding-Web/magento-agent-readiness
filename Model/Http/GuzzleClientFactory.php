<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Http;

use GuzzleHttp\Client;

/**
 * The one sanctioned place a Guzzle client is instantiated. Hand-written
 * rather than an ObjectManager-generated factory so the module's pure-PHP
 * unit tests (which run without the Magento framework) can construct it too.
 */
class GuzzleClientFactory
{
    /**
     * Create.
     *
     * @param array<string,mixed> $config Guzzle client options
     * @return Client
     */
    public function create(array $config = []): Client
    {
        return new Client($config);
    }
}
