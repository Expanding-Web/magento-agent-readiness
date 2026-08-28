<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Scanner;

use ExpandingWeb\AgentReadiness\Model\Scanner\ScanHttp;

/**
 * Canned-response ScanHttp for scanner tests. GET responses are keyed by URL
 * suffix ('/' is the root), POST responses by JSON-RPC method name, browser
 * responses by URL suffix. Anything unmatched is a 404.
 */
class FakeScanHttp extends ScanHttp
{
    /**
     * Constructor.
     *
     * @param array $responses
     * @param array $postResponses
     * @param array $browserResponses
     */
    public function __construct(
        private readonly array $responses = [],
        private readonly array $postResponses = [],
        private readonly array $browserResponses = []
    ) {
        // No parent constructor: every response below is canned.
    }

    /**
     * Get with user agent.
     *
     * @param string $url
     * @param string $userAgent
     * @return array
     */
    public function getWithUserAgent(string $url, string $userAgent): array
    {
        return $this->get($url);
    }

    /**
     * Get.
     *
     * @param string $url
     * @return array
     */
    public function get(string $url): array
    {
        return $this->match($this->responses, $url)
            ?? ['status' => 404, 'body' => '', 'content_type' => 'text/plain'];
    }

    /**
     * Get as browser.
     *
     * @param string $url
     * @return array
     */
    public function getAsBrowser(string $url): array
    {
        return $this->match($this->browserResponses, $url) ?? $this->get($url);
    }

    /**
     * Post.
     *
     * @param string $url
     * @param string $json
     * @param array $headers
     * @return array
     */
    public function post(string $url, string $json, array $headers = []): array
    {
        $method = (string)(json_decode($json, true)['method'] ?? '');

        return $this->postResponses[$method]
            ?? ['status' => 404, 'body' => '', 'content_type' => 'text/plain'];
    }

    private function match(array $map, string $url): ?array
    {
        foreach ($map as $suffix => $response) {
            if (str_ends_with($url, (string)$suffix)) {
                return $response;
            }
        }

        return null;
    }
}
