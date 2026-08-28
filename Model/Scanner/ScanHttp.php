<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * HTTP fetcher for the in-store readiness self-scan.
 *
 * Derived from the expandingweb.com public scanner's SafeHttp, minus the
 * SSRF hardening that exists to protect a *public* scanner from arbitrary
 * input: here the only target is the store's own configured base URL, which
 * may legitimately resolve to a private address (staging, local dev, origin
 * behind a proxy). Kept: manual redirect handling, 5s per-request timeout,
 * 2MB response cap, descriptive User-Agent.
 */
class ScanHttp
{
    public const USER_AGENT = 'ExpandingWebAgentReadiness/' . \ExpandingWeb\AgentReadiness\Model\Config::VERSION
        . ' (+https://expandingweb.com/; readiness self-scan)';

    /**
     * A mainstream browser User-Agent, used for exactly one diagnostic GET:
     * telling apart "the site is down" from "an edge/WAF rule blocks agent
     * user-agents while serving browsers".
     */
    public const BROWSER_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';

    private const MAX_BYTES = 2097152; // 2MB

    private const MAX_REDIRECTS = 3;

    /**
     * Lazily built Guzzle client, shared by every fetch in one scan.
     *
     * @var ?Client
     */
    private ?Client $client = null;

    /**
     * Constructor.
     *
     * @param bool $verifySsl
     * @param ?\ExpandingWeb\AgentReadiness\Model\Http\GuzzleClientFactory $clientFactory
     */
    public function __construct(
        private readonly bool $verifySsl = true,
        private ?\ExpandingWeb\AgentReadiness\Model\Http\GuzzleClientFactory $clientFactory = null
    ) {
    }

    /**
     * Get.
     *
     * Fetch a URL. Returns ['status' => int, 'body' => string, 'content_type'
     * => string, 'final_url' => string, 'headers' => array] or
     * ['error' => string].
     *
     * @param string $url
     * @return array
     */
    public function get(string $url): array
    {
        return $this->send('GET', $url);
    }

    /**
     * One diagnostic GET with a browser User-Agent (see BROWSER_USER_AGENT).
     *
     * @param string $url
     * @return array
     */
    public function getAsBrowser(string $url): array
    {
        return $this->send('GET', $url, null, ['User-Agent' => self::BROWSER_USER_AGENT]);
    }

    /**
     * Get with user agent.
     *
     * GET presenting an arbitrary User-Agent — the AGENT-01 probe, which has to
     * knock as GPTBot/ClaudeBot to see what the edge does to them.
     *
     * @param string $url
     * @param string $userAgent
     * @return array
     */
    public function getWithUserAgent(string $url, string $userAgent): array
    {
        return $this->send('GET', $url, null, ['User-Agent' => $userAgent]);
    }

    /**
     * POST a JSON body — the MCP conformance probe (JSON-RPC over HTTP POST).
     *
     * @param string $url
     * @param string $json
     * @param array $headers
     * @return array
     */
    public function post(string $url, string $json, array $headers = []): array
    {
        return $this->send('POST', $url, $json, $headers);
    }

    /**
     * Send.
     *
     * @param string $method
     * @param string $url
     * @param ?string $body
     * @param array $headers
     * @return array
     */
    private function send(string $method, string $url, ?string $body = null, array $headers = []): array
    {
        $seen = 0;
        while (true) {
            $invalid = $this->validate($url);
            if ($invalid !== null) {
                return ['error' => $invalid];
            }

            $options = [];
            if ($body !== null) {
                $options['body'] = $body;
            }
            if ($headers !== []) {
                $options['headers'] = $headers;
            }

            try {
                $response = $this->client()->request($method, $url, $options);
            } catch (GuzzleException $e) {
                return ['error' => $this->humanError($e->getMessage())];
            }

            $status = $response->getStatusCode();
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if (++$seen > self::MAX_REDIRECTS) {
                    return ['error' => 'Too many redirects'];
                }
                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    return ['error' => 'Redirect without Location header'];
                }
                // 301/302/303 downgrade a POST to a GET (RFC 9110 §15.4). A probe
                // that silently becomes a different request proves nothing about
                // the endpoint, so report the redirect instead of following it.
                if ($method !== 'GET' && in_array($status, [301, 302, 303], true)) {
                    return ['error' => 'The endpoint redirected the probe to a GET'];
                }
                $url = (string)UriResolver::resolve(new Uri($url), new Uri($location));

                continue;
            }

            $received = '';
            $stream = $response->getBody();
            while (!$stream->eof() && strlen($received) < self::MAX_BYTES) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                $received .= $chunk;
            }
            $stream->close();

            return [
                'status' => $status,
                'body' => $received,
                'content_type' => $response->getHeaderLine('Content-Type'),
                'final_url' => $url,
                'headers' => $response->getHeaders(),
            ];
        }
    }

    /**
     * Validate.
     *
     * @param string $url
     * @return ?string
     */
    private function validate(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return 'Malformed URL';
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'Only http and https URLs are scanned';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'URLs with credentials are not scanned';
        }

        return null;
    }

    /**
     * Client.
     *
     * @return Client
     */
    private function client(): Client
    {
        $factory = $this->clientFactory ??= new \ExpandingWeb\AgentReadiness\Model\Http\GuzzleClientFactory();

        return $this->client ??= $factory->create([
            'connect_timeout' => 3,
            'timeout' => 5,
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => true,
            'verify' => $this->verifySsl,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/json,text/plain,*/*',
                'Accept-Language' => 'en',
            ],
        ]);
    }

    /**
     * Human error.
     *
     * @param string $raw
     * @return string
     */
    private function humanError(string $raw): string
    {
        return match (true) {
            str_contains($raw, 'timed out'), str_contains($raw, 'timeout')
                => 'The server did not respond within 5 seconds',
            str_contains($raw, 'resolve') => 'The domain does not resolve — check the spelling and try again',
            str_contains($raw, 'SSL'), str_contains($raw, 'certificate')
                => 'The TLS certificate could not be verified',
            str_contains($raw, 'refused') => 'The server refused the connection',
            default => 'The server could not be reached',
        };
    }
}
