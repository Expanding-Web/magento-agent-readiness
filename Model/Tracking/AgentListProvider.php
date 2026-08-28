<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Tracking;

use ExpandingWeb\AgentReadiness\Model\Http\GuzzleClientFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * The agent-UA token list, refreshable without a module release. New agents
 * appear faster than release cycles turn around; when the merchant opts in
 * (Config::isAgentListRefreshEnabled) the daily cron fetches the current list,
 * and everything else falls back to the list compiled into AgentDetector.
 *
 * The fetch carries no payload at all — it is a plain GET for a public list,
 * and it only ever happens with the opt-in switched on.
 */
class AgentListProvider
{
    public const SOURCE = 'https://expandingweb.com/api/module/agent-ua-list';

    private const CACHE_KEY = 'expw_readiness_ua_list';

    private const CACHE_TAG = 'EXPW_READINESS_UA_LIST';

    /** A stale subscription list still beats none; the daily cron renews it long before this. */
    private const CACHE_TTL = 604800; // 7 days

    /** @var array<string, string>|null */
    private ?array $tokens = null;

    /**
     * Constructor.
     *
     * @param CacheInterface $cache
     * @param SerializerInterface $serializer
     * @param GuzzleClientFactory $clientFactory
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly SerializerInterface $serializer,
        private readonly GuzzleClientFactory $clientFactory
    ) {
    }

    /**
     * Tokens.
     *
     * Token => canonical agent name, ordered as fetched (more specific
     * tokens first); the compiled-in list when no fetched list is cached.
     *
     * @return array<string,string>
     */
    public function tokens(): array
    {
        if ($this->tokens !== null) {
            return $this->tokens;
        }

        $raw = $this->cache->load(self::CACHE_KEY);
        if (is_string($raw) && $raw !== '') {
            $list = $this->serializer->unserialize($raw);
            if (is_array($list) && $list !== []) {
                return $this->tokens = $list;
            }
        }

        return $this->tokens = AgentDetector::AGENTS;
    }

    /**
     * Fetch the current list and cache it.
     *
     * Any failure leaves the previous state untouched — the fallback list means this can never break detection, only
     * fail to improve it.
     *
     * @return bool
     */
    public function refresh(): bool
    {
        try {
            $response = $this->clientFactory
                ->create(['timeout' => 10, 'connect_timeout' => 3, 'http_errors' => false])
                ->get(self::SOURCE);
            if ($response->getStatusCode() !== 200) {
                return false;
            }
            $body = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $e) {
            unset($e);

            return false;
        }

        $list = $this->sanitize(is_array($body) ? ($body['agents'] ?? null) : null);
        if ($list === []) {
            return false;
        }

        $this->cache->save($this->serializer->serialize($list), self::CACHE_KEY, [self::CACHE_TAG], self::CACHE_TTL);
        $this->tokens = $list;

        return true;
    }

    /**
     * Sanitize.
     *
     * Only plausible token => name string pairs survive: the list ends up in
     * substring matching and on the dashboard, so shape is a contract.
     *
     * @param mixed $agents
     * @return array<string,string>
     */
    private function sanitize(mixed $agents): array
    {
        if (!is_array($agents)) {
            return [];
        }
        $list = [];
        foreach ($agents as $token => $name) {
            if (!is_string($token) || !is_string($name)) {
                continue;
            }
            $token = trim($token);
            $name = trim($name);
            if ($token === '' || $name === '' || strlen($token) > 64 || strlen($name) > 64) {
                continue;
            }
            $list[$token] = $name;
        }

        return $list;
    }
}
