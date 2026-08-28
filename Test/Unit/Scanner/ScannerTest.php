<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Scanner;

use ExpandingWeb\AgentReadiness\Model\Scanner\DomainBlocked;
use ExpandingWeb\AgentReadiness\Model\Scanner\DomainUnreachable;
use ExpandingWeb\AgentReadiness\Model\Scanner\Scanner;
use ExpandingWeb\AgentReadiness\Model\Scanner\UcpProfile;
use PHPUnit\Framework\TestCase;

/**
 * The check logic is a verbatim port of the expandingweb.com public scanner
 * (which carries the exhaustive per-check suite); these tests prove the port
 * behaves inside this module: a fully agent-ready store scores 8/8, the
 * hardened semantics still bite, and scan-level outcomes (unreachable,
 * edge-blocked) surface as their own exceptions rather than fake verdicts.
 */
class ScannerTest extends TestCase
{
    private const BASE = 'https://shop.example.com';

    /**
     * Test fully ready store scores eight of eight.
     */
    public function testFullyReadyStoreScoresEightOfEight(): void
    {
        $scanner = new Scanner(new FakeScanHttp($this->readyStore(), $this->mcpServer()));
        $result = $scanner->run(self::BASE);

        $failing = array_filter($result['results'], fn (array $r) => $r['status'] !== 'pass');
        $this->assertSame(
            [],
            array_map(fn (array $r) => $r['id'].': '.$r['verdict'], $failing),
            'every check should pass against the reference-shaped store'
        );
        $this->assertSame(8, $result['passed']);
        $this->assertSame(8, $result['applicable']);
        $this->assertSame('Trail Boot Pro', $result['product']['name']);
        $this->assertSame('189.00', $result['product']['price']);
        $this->assertSame('EUR', $result['product']['currency']);
    }

    /**
     * Test empty ucp manifest fails as non-conforming.
     */
    public function testEmptyUcpManifestFailsAsNonConforming(): void
    {
        $store = $this->readyStore();
        $store['/.well-known/ucp']['body'] = '{}';

        $checks = $this->checksById($store);

        $this->assertSame('fail', $checks['UCP-01']['status']);
        $this->assertStringContainsString(UcpProfile::VERSION, $checks['UCP-01']['verdict']);
        $this->assertStringContainsString('"ucp" object', $checks['UCP-01']['verdict']);
    }

    /**
     * Test pre-standard draft manifest (version string in "ucp") fails.
     */
    public function testPreStandardDraftManifestFails(): void
    {
        $store = $this->readyStore();
        $store['/.well-known/ucp']['body'] = json_encode([
            'ucp' => '2026-01',
            'capabilities' => ['mcp' => ['endpoint' => self::BASE.'/mcp']],
        ]);

        $checks = $this->checksById($store);

        $this->assertSame('fail', $checks['UCP-01']['status']);
        $this->assertStringContainsString('pre-standard draft', $checks['UCP-01']['verdict']);
    }

    /**
     * Test mcp endpoint without tools fails.
     */
    public function testMcpEndpointWithoutToolsFails(): void
    {
        $scanner = new Scanner(new FakeScanHttp(
            $this->readyStore(),
            ['initialize' => $this->mcpServer()['initialize'], 'tools/list' => $this->jsonRpc(['tools' => []])]
        ));
        $checks = $this->keyById($scanner->run(self::BASE)['results']);

        $this->assertSame('fail', $checks['MCP-01']['status']);
        $this->assertStringContainsString('exposes no tools', $checks['MCP-01']['verdict']);
    }

    /**
     * Test robots blocking an ai crawler fails bot01.
     */
    public function testRobotsBlockingAnAiCrawlerFailsBot01(): void
    {
        $store = $this->readyStore();
        $store['/robots.txt']['body'] = "User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\nAllow: /\n";

        $checks = $this->checksById($store);

        $this->assertSame('fail', $checks['BOT-01']['status']);
        $this->assertStringContainsString('GPTBot', $checks['BOT-01']['verdict']);
    }

    /**
     * Test product path disallow fails bot01 even when root is allowed.
     */
    public function testProductPathDisallowFailsBot01EvenWhenRootIsAllowed(): void
    {
        $store = $this->readyStore();
        $store['/robots.txt']['body'] = "User-agent: ClaudeBot\nDisallow: /products/\n\nUser-agent: *\nAllow: /\n";

        $checks = $this->checksById($store);

        $this->assertSame('fail', $checks['BOT-01']['status']);
        $this->assertStringContainsString('product pages', $checks['BOT-01']['verdict']);
        $this->assertStringContainsString('ClaudeBot', $checks['BOT-01']['verdict']);
    }

    /**
     * Test missing llms txt fails.
     */
    public function testMissingLlmsTxtFails(): void
    {
        $store = $this->readyStore();
        unset($store['/llms.txt']);

        $checks = $this->checksById($store);

        $this->assertSame('fail', $checks['LLMS-01']['status']);
    }

    /**
     * Test invalid gtin earns nothing in feed scoring.
     */
    public function testInvalidGtinEarnsNothingInFeedScoring(): void
    {
        $store = $this->readyStore();
        // Same product, GTIN check digit off by one.
        $store['/products/trail-boot-pro'] = $this->productPage(gtin: '4006381333932');
        $store['/products/shell-jacket'] = $store['/products/trail-boot-pro'];
        $store['/products/summit-pack'] = $store['/products/trail-boot-pro'];

        $checks = $this->checksById($store);

        $this->assertStringContainsString('invalid GS1 check digit', $checks['FEED-01']['verdict']);
    }

    /**
     * Test edge block with browser passthrough names the waf rule.
     */
    public function testEdgeBlockWithBrowserPassthroughNamesTheWafRule(): void
    {
        $store = $this->readyStore();
        $store['/'] = ['status' => 403, 'body' => 'Forbidden', 'content_type' => 'text/html'];

        $scanner = new Scanner(new FakeScanHttp(
            $store,
            [],
            ['/' => ['status' => 200, 'body' => '<html><body>Welcome</body></html>', 'content_type' => 'text/html']]
        ));

        $this->expectException(DomainBlocked::class);
        $this->expectExceptionMessageMatches('/serves browsers but refused the scanner/');
        $scanner->run(self::BASE);
    }

    /**
     * Test unreachable domain throws with direction.
     */
    public function testUnreachableDomainThrowsWithDirection(): void
    {
        $error = ['error' => 'The server could not be reached'];
        $scanner = new Scanner(new FakeScanHttp([
            '/' => $error,
            '/robots.txt' => $error,
            '/.well-known/ucp' => $error,
            '/llms.txt' => $error,
            '/sitemap.xml' => $error,
        ]));

        $this->expectException(DomainUnreachable::class);
        $scanner->run(self::BASE);
    }

    /**
     * Test valid gtin checksum.
     */
    public function testValidGtinChecksum(): void
    {
        $this->assertTrue(Scanner::validGtin('4006381333931'));
        $this->assertTrue(Scanner::validGtin('12345670'));
        $this->assertFalse(Scanner::validGtin('4006381333932'));
        $this->assertFalse(Scanner::validGtin('123'));
        $this->assertFalse(Scanner::validGtin('not-a-gtin'));
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    /**
     * Ready store.
     *
     * @return array<string,array> canned GET responses for an 8/8 store
     */
    private function readyStore(): array
    {
        $productLinks = '<a href="/products/trail-boot-pro">Boot</a>'
            . '<a href="/products/shell-jacket">Jacket</a>'
            . '<a href="/products/summit-pack">Pack</a>';

        return [
            '/.well-known/ucp' => [
                'status' => 200,
                'content_type' => 'application/json',
                // Built by the same class our own storefronts publish with:
                // if it drifts from the specification, both sides move together.
                'body' => json_encode(['ucp' => UcpProfile::catalogOnly(self::BASE.'/mcp')]),
            ],
            '/robots.txt' => [
                'status' => 200,
                'content_type' => 'text/plain',
                // CRAWL-01: search and faceted URLs bounded, catalog open.
                'body' => "User-agent: *\nDisallow: /catalogsearch/\nDisallow: /search\nDisallow: /*?\n"
                    ."Sitemap: ".self::BASE."/sitemap.xml\n",
            ],
            '/llms.txt' => [
                'status' => 200,
                'content_type' => 'text/plain',
                'body' => "# Example Shop\n\n> Outdoor gear.\n\n## Catalog\n\n"
                    ."- [Boots](".self::BASE."/products/trail-boot-pro)\n\n"
                    ."## Machine endpoints\n\n- [UCP](".self::BASE."/.well-known/ucp)\n",
            ],
            '/sitemap.xml' => [
                'status' => 200,
                'content_type' => 'application/xml',
                'body' => '<urlset>'
                    .'<url><loc>'.self::BASE.'/products/trail-boot-pro</loc></url>'
                    .'<url><loc>'.self::BASE.'/products/shell-jacket</loc></url>'
                    .'<url><loc>'.self::BASE.'/products/summit-pack</loc></url>'
                    .'</urlset>',
            ],
            '/' => [
                'status' => 200,
                'content_type' => 'text/html',
                'body' => '<!DOCTYPE html><html><body><main><p>'
                    .str_repeat('We sell hiking boots, shell jackets and packs for mountain trails. ', 20)
                    .'</p>'.$productLinks.'</main></body></html>',
                'headers' => [],
            ],
            '/products/trail-boot-pro' => $this->productPage(),
            '/products/shell-jacket' => $this->productPage(name: 'Shell Jacket'),
            '/products/summit-pack' => $this->productPage(name: 'Summit Pack'),
        ];
    }

    /**
     * Product page.
     *
     * @param string $name
     * @param string $gtin
     * @return array
     */
    private function productPage(string $name = 'Trail Boot Pro', string $gtin = '4006381333931'): array
    {
        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $name,
            'description' => 'Waterproof hiking boot.',
            'sku' => 'TBP-42',
            'gtin13' => $gtin,
            'brand' => ['@type' => 'Brand', 'name' => 'Nord Trail'],
            'image' => self::BASE.'/media/boot.jpg',
            'url' => self::BASE.'/products/trail-boot-pro',
            'category' => 'Footwear',
            'aggregateRating' => ['@type' => 'AggregateRating', 'ratingValue' => 4.7, 'reviewCount' => 41],
            'offers' => [
                '@type' => 'Offer',
                'price' => '189.00',
                'priceCurrency' => 'EUR',
                'availability' => 'https://schema.org/InStock',
                'itemCondition' => 'https://schema.org/NewCondition',
                'priceValidUntil' => date('Y-m-d', strtotime('+1 year')),
                'shippingDetails' => ['@type' => 'OfferShippingDetails'],
                'hasMerchantReturnPolicy' => ['@type' => 'MerchantReturnPolicy'],
                'seller' => ['@type' => 'Organization', 'name' => 'Example Shop'],
            ],
        ];

        return [
            'status' => 200,
            'content_type' => 'text/html',
            'body' => '<html><head><script type="application/ld+json">'
                .json_encode($jsonLd)
                .'</script></head><body><p>'.str_repeat('Product detail. ', 50).'</p></body></html>',
        ];
    }

    /**
     * Mcp server.
     *
     * @return array<string,array> canned JSON-RPC responses of a conforming MCP server
     */
    private function mcpServer(): array
    {
        return [
            'initialize' => $this->jsonRpc([
                'protocolVersion' => '2025-11-25',
                'serverInfo' => ['name' => 'example-shop-mcp', 'version' => '1.0'],
                'capabilities' => ['tools' => new \stdClass()],
            ]),
            'tools/list' => $this->jsonRpc([
                'tools' => [[
                    'name' => 'search_products',
                    'description' => 'Search the catalog',
                    'inputSchema' => ['type' => 'object'],
                ]],
            ]),
        ];
    }

    /**
     * Json rpc.
     *
     * @param array $result
     * @return array
     */
    private function jsonRpc(array $result): array
    {
        return [
            'status' => 200,
            'content_type' => 'application/json',
            'body' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]),
        ];
    }

    /**
     * Checks by id.
     *
     * @param array $store
     * @return array<string,array> checks keyed by id
     */
    private function checksById(array $store): array
    {
        $scanner = new Scanner(new FakeScanHttp($store, $this->mcpServer()));

        return $this->keyById($scanner->run(self::BASE)['results']);
    }

    /**
     * Key by id.
     *
     * @param array $results
     * @return array
     */
    private function keyById(array $results): array
    {
        $byId = [];
        foreach ($results as $result) {
            $byId[$result['id']] = $result;
        }

        return $byId;
    }
}
