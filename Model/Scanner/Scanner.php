<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Model\Scanner;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * Runs the eight agent-readiness checks against a store URL — the same check
 * ids, semantics and verdict language as the public scanner on
 * expandingweb.com (https://expandingweb.com/#scan), ported to run
 * in-process against the store's own base URL (self-scan).
 *
 * DO NOT EDIT BY HAND: regenerate with bin/port-scanner.php when the
 * upstream file changes, so the two copies cannot drift.
 *
 * Fetch budget (spec §6.1): at most five page URLs per domain — the root,
 * robots.txt and up to three sampled product URLs — plus the small well-known
 * text files the checks are named after (/.well-known/ucp, /llms.txt,
 * sitemap.xml), plus one re-request of the root per AGENT_PROBES entry (same
 * URL, different User-Agent, issued in the same sequential phase), plus at
 * most SITEMAP_MAX_FETCHES further sitemap documents
 * when the catalog is only reachable through a <sitemapindex> or a location
 * declared in robots.txt. The wall clock below caps all of it regardless.
 * Wall-clock budget: 60 seconds; per-request timeout lives in ScanHttp (5s).
 *
 * To add a check: add ['id' => ..., 'name' => ...] to CHECKS and a matching
 * checkXxx() method returning [status, verdict] where status is one of
 * pass | fail | na. See README "Adding a scanner check".
 */
class Scanner
{
    public const CHECKS = [
        ['id' => 'UCP-01', 'name' => '/.well-known/ucp profile conforming to UCP '.UcpProfile::VERSION],
        ['id' => 'MCP-01', 'name' => 'Advertised MCP endpoint reachable'],
        ['id' => 'BOT-01', 'name' => 'robots.txt policy for AI shopping crawlers'],
        ['id' => 'AGENT-01', 'name' => 'AI agent user-agents served at the edge'],
        ['id' => 'CRAWL-01', 'name' => 'Crawl limits on search and faceted URLs'],
        ['id' => 'LLMS-01', 'name' => '/llms.txt present'],
        ['id' => 'FEED-01', 'name' => 'Product structured data completeness (25+ agent attributes)'],
        ['id' => 'SCHEMA-01', 'name' => 'Product, Offer, AggregateRating JSON-LD on a product page'],
    ];

    /**
     * Bez Google-Extended (usunięty 2026-08-20): to token sterujący użyciem
     * treści przez produkty Gemini, nie crawler wykonujący requesty — sklep,
     * który blokuje wyłącznie jego, odciął się od treningu, nie od zakupów,
     * i nie zasługuje na werdykt „robots.txt blocks…".
     */
    private const BOTS = [
        'GPTBot', 'ClaudeBot', 'PerplexityBot', 'OAI-SearchBot',
        'ChatGPT-User', 'Claude-User', 'Applebot-Extended', 'Amazonbot', 'Bingbot',
        'meta-externalagent', 'CCBot',
    ];

    /**
     * Catalog paths probed per bot in BOT-01: a store that lets an AI crawler
     * read the homepage but walls off every product URL is just as invisible
     * to shopping agents as one that blocks the root. The sampled product's
     * own path is appended when one was found.
     */
    private const PRODUCT_PATH_PROBES = ['/product/', '/products/', '/catalog/', '/p/'];

    /**
     * User agents probed live by AGENT-01. robots.txt states a policy; the
     * edge states the truth, and the two disagree constantly — a store can
     * publish "Allow: /" for GPTBot and still have a CDN rule answering 403
     * to that exact token. The strings are the ones the crawlers publish, and
     * they are what an edge rule matches on, which is the whole point of
     * sending them. Diagnosis only (see ScanHttp::getWithUserAgent).
     */
    private const AGENT_PROBES = [
        'GPTBot' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2; +https://openai.com/gptbot',
        'ClaudeBot' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)',
    ];

    /**
     * URL classes that cost a store far more to serve than they can ever
     * return: catalog search and faceted navigation generate a combinatorial
     * number of distinct URLs, each one a cache miss and a database query.
     * They are what turns a crawl into an outage, and CRAWL-01 asks whether
     * anything in robots.txt bounds them.
     */
    private const SEARCH_PATH_PROBES = ['/catalogsearch/result/', '/search', '/catalogsearch/advanced/result/'];

    /**
     * Statuses that mean "we were refused", not "the artifact is missing".
     * Bot management answers 401/403/429 and edge platforms answer 503 to an
     * unfamiliar user agent. Reporting either as a failed check asserts
     * something about the merchant's store that we never observed — and the
     * merchant can see we are wrong, on the one artifact meant to earn trust.
     */
    private const EDGE_BLOCK_STATUSES = [401, 403, 407, 429, 451, 503];

    /**
     * How many weighted points (of FEED_MAX_POINTS) a product must score for
     * FEED-01 to pass. The eight attributes an agent cannot transact without
     * (FEED_CRITICAL_ATTRIBUTES) count double; the threshold keeps the old
     * ~44% bar. Published in the verdict: a threshold the merchant cannot see
     * is a score they cannot argue with, which is the opposite of what this
     * scanner is for.
     */
    public const FEED_PASS_MARK = 16;

    /** 8 critical attributes × 2 + 19 ordinary × 1. */
    public const FEED_MAX_POINTS = 35;

    /**
     * Attributes weighted ×2 in FEED-01: without these an agent cannot quote
     * a price, promise delivery or identify the product across catalogs.
     */
    private const FEED_CRITICAL_ATTRIBUTES = [
        'name', 'image', 'gtin',
        'offers.price', 'offers.priceCurrency', 'offers.availability',
        'offers.shippingDetails', 'offers.hasMerchantReturnPolicy',
    ];

    /**
     * Domyślny budżet zegarowy jednego skanu — tyle, ile odwiedzający jest
     * skłonny czekać na panelu. Przebieg wsadowy nie ma nikogo czekającego,
     * więc podnosi go przez `withBudget()`; ta stała zostaje wartością dla
     * ścieżki przeglądarkowej i dla portu in-store.
     */
    protected const BUDGET_SECONDS = 60.0;

    /**
     * Nadpisanie budżetu dla wywołań, w których nikt nie czeka na odpowiedź
     * (`prospects:scan`, `agentic:reference-scan`). Wprowadzone, bo przy 15 s
     * i ośmiu checkach przebieg po 1877 sklepach uciął ogon listy: SCHEMA-01,
     * wykonywany ostatni, nie zdążył się policzyć na 232 sklepach — 12,5%
     * próby. Budżet jest po to, żeby nie kazać człowiekowi czekać; wsadowo
     * kupował wyłącznie brak pomiaru.
     */
    private ?float $budgetOverride = null;

    /** How many product pages FEED-01 samples at most (spec: budget +2 GETs). */
    private const FEED_MAX_PRODUCTS = 3;

    /**
     * Extra GETs allowed while locating a sitemap that actually lists products.
     * Measured against the 1,869-store benchmark run, where FEED-01 and
     * SCHEMA-01 came back "not decidable" for 1,245 stores — two thirds of the
     * sample — because /sitemap.xml alone almost never yields a product URL on
     * a real Magento store. Three causes, all common:
     *
     *  - Magento splits any sizeable catalog, so /sitemap.xml is a
     *    <sitemapindex> pointing at /media/sitemap/sitemap-1-1.xml. The index
     *    carries no product URLs at all.
     *  - Plenty of stores answer /sitemap.xml with a 404 HTML page and declare
     *    the real location in robots.txt.
     *  - Where a <urlset> does exist, its opening entries are category pages;
     *    taking the first match sampled a category and found no Product.
     */
    private const SITEMAP_MAX_FETCHES = 2;

    /**
     * How many candidate URLs the primary sample may try before giving up.
     * A candidate is only disproved by fetching it, and one category page
     * slipping to the front of the list used to sink the whole check.
     */
    private const PRIMARY_PRODUCT_ATTEMPTS = 3;

    /**
     * Protocol version offered in the MCP initialize probe. MCP negotiates:
     * a server on an older revision answers with its own version, which is a
     * pass — the check proves the handshake completes, not that we match.
     */
    private const MCP_PROTOCOL_VERSION = '2025-11-25';

    /**
     * Below this many characters of server-rendered visible text, a page is
     * treated as a JavaScript app shell rather than a rendered document.
     * Measured: a headless Magento PWA shell ≈ 200 chars, a server-rendered
     * storefront ≈ 14,000.
     */
    private const SERVER_RENDERED_MIN_CHARS = 400;

    private const PRODUCT_ATTRIBUTES = [
        'name', 'description', 'sku', 'gtin', 'mpn', 'brand', 'image', 'url',
        'category', 'color', 'size', 'material', 'weight', 'model', 'itemCondition',
        'aggregateRating', 'review', 'audience', 'additionalProperty',
        'offers.price', 'offers.priceCurrency', 'offers.availability',
        'offers.itemCondition', 'offers.priceValidUntil', 'offers.shippingDetails',
        'offers.hasMerchantReturnPolicy', 'offers.seller',
    ];

    private float $startedAt;

    /** @var array<string, array> memoized fetch results */
    private array $fetched = [];

    public function __construct(private readonly ScanHttp $http)
    {
    }

    /** Budżet zegarowy dla tego skanera; patrz `$budgetOverride`. */
    public function withBudget(float $seconds): static
    {
        $this->budgetOverride = $seconds;

        return $this;
    }

    /**
     * @param  ?string  $productUrl  a known product URL to sample. The public
     *                               scan has to guess one from the sitemap and homepage links, where a
     *                               category page ending in .html is indistinguishable from a product;
     *                               a caller that knows the catalog (the in-store Magento module) passes
     *                               the truth instead of letting the heuristic speak for the merchant.
     * @return array{results: list<array{id:string,name:string,status:string,verdict:string}>, passed:int, applicable:int, product:?array{name:string,price?:string,currency?:string}}
     */
    public function run(string $url, ?string $productUrl = null): array
    {
        $this->startedAt = microtime(true);
        $this->fetched = [];
        if ($productUrl !== null && $productUrl !== '') {
            $this->fetched['product_url_hint'] = $productUrl;
        }
        $base = $this->baseUrl($url);

        // Phase 1 — the independent fetches, AGENT-01 probes included.
        // Sequential here (the public scanner runs them concurrently): a
        // self-scan from cron has no visitor waiting on it, and seven GETs
        // against one's own store fit the budget comfortably.
        foreach ([
            'root' => $base.'/',
            'robots' => $base.'/robots.txt',
            'ucp' => $base.'/.well-known/ucp',
            'llms' => $base.'/llms.txt',
            'sitemap' => $base.'/sitemap.xml',
        ] as $key => $target) {
            $this->fetched[$key] = $this->http->get($target);
        }
        foreach (self::AGENT_PROBES as $bot => $userAgent) {
            $this->fetched['agent_probe_'.$bot] = $this->http->getWithUserAgent($base.'/', $userAgent);
        }

        // If literally nothing answered, the domain is unreachable — that is a
        // scan-level failure with direction, not six identical check failures.
        if (count(array_filter($this->fetched, fn ($r) => ! isset($r['error']))) === 0) {
            // ScanHttp already says what went wrong and, where it can, what to
            // do about it. Only add direction when its message has none, or the
            // visitor reads the same instruction twice in one sentence.
            $reason = $this->fetched['root']['error'] ?? 'The server could not be reached';
            throw new DomainUnreachable(
                str_contains($reason, 'try again')
                    ? $reason.'. The scan needs a publicly reachable https site.'
                    : $reason.'. Check the domain and try again — the scan needs a publicly reachable https site.'
            );
        }

        // The root document anchors four of the six checks. If bot management
        // refuses it, every downstream verdict would describe our own rejection
        // rather than the store, so the scan stops and says so. We do not work
        // around blocks (spec §6.2) — that is a selling point, not a limitation.
        if ($this->blockedAtEdge($this->fetched['root'])) {
            // One diagnostic GET with a browser UA: if the same page answers
            // 200 to a browser, the refusal is not an outage but an edge/WAF
            // rule aimed at agent user-agents — worth naming, because it is
            // the single most common cause of AI invisibility. Diagnosis only:
            // we never scan through the block (spec §6.2).
            $browser = $this->http->getAsBrowser($base.'/');
            if (! isset($browser['error']) && ($browser['status'] ?? 0) === 200) {
                throw new DomainBlocked(sprintf(
                    'The store serves browsers but refused the scanner at the edge (HTTP %d) — the edge/WAF '
                    .'blocks AI agent user-agents while serving browsers. This is the most common cause of AI '
                    .'invisibility, typically a Cloudflare "block AI bots" setting. We do not work around blocks, '
                    .'so the public checks cannot run. Allowlist %s and scan again, or request a readiness review '
                    .'and we will assess the store with you.',
                    $this->fetched['root']['status'],
                    ScanHttp::USER_AGENT,
                ));
            }

            throw new DomainBlocked(sprintf(
                'The store refused the scanner at the edge (HTTP %d) — bot management is blocking %s. '
                .'We do not work around blocks, so the public checks cannot run. Allowlist that user agent '
                .'and scan again, or request a readiness review and we will assess the store with you.',
                $this->fetched['root']['status'],
                ScanHttp::USER_AGENT,
            ));
        }

        $results = [];
        foreach (self::CHECKS as $check) {
            if ($this->overBudget()) {
                // `na`, nie `fail`. Check, do którego skan nie dojechał, nie
                // powiedział o sklepie NICZEGO — zapisany jako porażka staje
                // się zarzutem, którego nikt nie zmierzył, i wchodzi wprost do
                // benchmarku oraz do folderu wysyłanego pocztą. Przebieg
                // 2026-08-18 miał tak 232 sklepy na samym SCHEMA-01.
                [$status, $verdict] = ['na', sprintf(
                    'Not measured — the %d-second scan budget ran out before this check',
                    $this->budget(),
                )];
            } else {
                $method = 'check'.str_replace('-', '', $check['id']);
                [$status, $verdict] = $this->$method($base);
            }
            $results[] = $check + ['status' => $status, 'verdict' => $verdict];
        }

        $passed = count(array_filter($results, fn ($r) => $r['status'] === 'pass'));
        $applicable = count(array_filter($results, fn ($r) => in_array($r['status'], ['pass', 'fail'], true)));

        return [
            'results' => $results,
            'passed' => $passed,
            'applicable' => $applicable,
            'product' => $this->productFacts(),
        ];
    }

    /**
     * Quotable facts about the sampled product, for the agent's-eye
     * transcript: name, and listed price + currency when the offer carries
     * them in a shape we would put in front of the store's own owner. The
     * values come from the target's JSON-LD, so they are sanitised here and
     * escaped again wherever they are rendered.
     */
    private function productFacts(): ?array
    {
        $sampled = $this->fetched['product_result'] ?? null;
        if (! isset($sampled['data'])) {
            return null;
        }

        $name = $sampled['data']['name'] ?? null;
        if (! is_string($name)) {
            return null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? '');
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > 80) {
            $name = rtrim(mb_substr($name, 0, 79)).'…';
        }

        $facts = ['name' => $name];

        $offers = $sampled['data']['offers'] ?? null;
        $offer = is_array($offers) ? (array_is_list($offers) ? ($offers[0] ?? null) : $offers) : null;
        if (is_array($offer)) {
            $price = $offer['price'] ?? $offer['lowPrice'] ?? null;
            if ((is_string($price) || is_numeric($price)) && preg_match('/^\d{1,10}([.,]\d{1,4})?$/', (string) $price)) {
                $facts['price'] = (string) $price;
                $currency = $offer['priceCurrency'] ?? null;
                if (is_string($currency) && preg_match('/^[A-Za-z]{3}$/', $currency)) {
                    $facts['currency'] = strtoupper($currency);
                }
            }
        }

        return $facts;
    }

    // ── Checks ───────────────────────────────────────────────────────────

    private function checkUCP01(string $base): array
    {
        $r = $this->fetched['ucp'];
        if (isset($r['error'])) {
            return ['fail', 'Could not fetch /.well-known/ucp — '.$r['error']];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'The edge refused the request for /.well-known/ucp (HTTP '.$r['status'].') — we cannot tell whether a manifest exists'];
        }
        if ($r['status'] !== 200) {
            // UCP describes commerce: services, capabilities and payment
            // handlers over a catalog. A domain with no catalog has nothing to
            // put in a profile, and marking it failed would sell a fix that
            // does not apply — the same reasoning FEED-01 already applies.
            $product = $this->sampledProduct($base);
            if (isset($product['na'])) {
                return ['na', 'No product catalog detected — UCP describes commerce operations over a catalog, so the check is not applicable to this domain'];
            }

            return ['fail', 'No UCP manifest at /.well-known/ucp (HTTP '.$r['status'].')'];
        }
        $json = json_decode($r['body'], true);
        if (! is_array($json)) {
            return ['fail', '/.well-known/ucp exists but is not valid JSON'];
        }

        // Parsing is not conforming. UCP 2026-04-08 fixes the document shape
        // (ucp.json#/$defs/business_schema) and an agent's client validates
        // against it, so anything else is unusable however well-meant — the
        // pre-standard drafts that put a version string in "ucp" included.
        $verdict = UcpProfile::validate($json);
        if ($verdict['errors'] !== []) {
            return ['fail', '/.well-known/ucp does not conform to UCP '.UcpProfile::VERSION.' — '
                .implode('; ', array_slice($verdict['errors'], 0, 3))
                .(count($verdict['errors']) > 3 ? ' (+'.(count($verdict['errors']) - 3).' more)' : '')];
        }

        return ['pass', $verdict['summary']
            .($verdict['notes'] === [] ? '' : ' — note: '.implode('; ', $verdict['notes']))];
    }

    private function checkMCP01(string $base): array
    {
        $endpoint = null;

        $ucp = $this->fetched['ucp'];
        if (! isset($ucp['error']) && $ucp['status'] === 200) {
            $json = json_decode($ucp['body'], true);
            if (is_array($json)) {
                $endpoint = $this->findMcpUrl($json);
            }
        }
        if ($endpoint === null) {
            $root = $this->fetched['root'];
            if (! isset($root['error']) && preg_match('/<link[^>]+rel=["\']mcp["\'][^>]+href=["\']([^"\']+)["\']/i', $root['body'] ?? '', $m)) {
                $endpoint = $m[1];
            }
        }
        if ($endpoint === null) {
            return ['fail', 'No MCP endpoint advertised (checked the UCP manifest and page metadata)'];
        }

        // Reachability proved nothing: a 404 HTML page is "reachable". MCP is
        // JSON-RPC over POST and its lifecycle requires `initialize` before any
        // other request, so the only honest probe is the handshake itself.
        $r = $this->http->post($endpoint, json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::MCP_PROTOCOL_VERSION,
                'capabilities' => new \stdClass,
                'clientInfo' => ['name' => 'ExpandingWebAgentReadiness', 'version' => '1.0'],
            ],
        ], JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]);

        if (isset($r['error'])) {
            return ['fail', 'Advertised MCP endpoint unreachable — '.$r['error']];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'Advertised MCP endpoint requires authorisation (HTTP '.$r['status'].') — conformance cannot be assessed from outside'];
        }
        if ($r['status'] >= 400) {
            return ['fail', 'Advertised MCP endpoint answered HTTP '.$r['status'].' to an MCP initialize request'];
        }

        $message = $this->jsonRpcMessage($r);
        if ($message === null) {
            return ['fail', 'Advertised MCP endpoint answered, but not with a JSON-RPC 2.0 message — nothing is listening for MCP there'];
        }
        if (isset($message['error'])) {
            $detail = $message['error']['message'] ?? 'no message';

            return ['fail', 'MCP initialize was rejected by the server — '.$detail];
        }

        $result = $message['result'] ?? null;
        if (! is_array($result) || ! isset($result['protocolVersion'])) {
            return ['fail', 'MCP initialize returned no protocolVersion — the endpoint does not complete the MCP handshake'];
        }

        $server = $result['serverInfo']['name'] ?? parse_url($endpoint, PHP_URL_HOST);
        $identity = sprintf(
            'protocol %s, server %s',
            is_string($result['protocolVersion']) ? $result['protocolVersion'] : 'unknown',
            is_string($server) ? $server : 'unknown',
        );

        // A completed handshake with nothing behind it is a lobby, not a
        // shop: the endpoint only earns a pass when tools/list offers an
        // agent at least one thing to call.
        $r = $this->http->post($endpoint, json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => new \stdClass,
        ], JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ]);

        if (isset($r['error'])) {
            return ['fail', 'MCP initialize completes ('.$identity.') but tools/list is unreachable — '.$r['error']];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'MCP initialize completes ('.$identity.') but tools/list requires authorisation (HTTP '.$r['status'].') — the toolset cannot be assessed from outside'];
        }

        $message = $this->jsonRpcMessage($r);
        if ($message === null || $r['status'] >= 400) {
            return ['fail', 'MCP initialize completes ('.$identity.') but tools/list got no JSON-RPC answer (HTTP '.$r['status'].')'];
        }
        if (isset($message['error'])) {
            return ['fail', 'MCP initialize completes ('.$identity.') but tools/list was rejected — '.($message['error']['message'] ?? 'no message')];
        }

        $tools = $message['result']['tools'] ?? null;
        $tools = is_array($tools) ? array_values(array_filter($tools, 'is_array')) : [];
        if ($tools === []) {
            return ['fail', 'MCP endpoint responds ('.$identity.') but exposes no tools — an agent that connects has nothing to call'];
        }

        $described = count(array_filter(
            $tools,
            fn (array $t) => ! empty($t['description']) && ! empty($t['inputSchema']),
        ));

        return ['pass', sprintf(
            'MCP endpoint completes the initialize handshake (%s) and lists %d tool%s, %d with a description and input schema',
            $identity,
            count($tools),
            count($tools) === 1 ? '' : 's',
            $described,
        )];
    }

    /**
     * Decode a JSON-RPC message from an MCP response. Streamable HTTP may
     * answer either with a JSON object or with an SSE stream whose first
     * `data:` field carries the message.
     */
    private function jsonRpcMessage(array $r): ?array
    {
        $body = trim($r['body'] ?? '');
        if ($body === '') {
            return null;
        }

        if (stripos($r['content_type'] ?? '', 'text/event-stream') !== false
            || str_starts_with($body, 'event:') || str_starts_with($body, 'data:')) {
            $payload = '';
            foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $payload .= ltrim(substr($line, 5));
                }
            }
            $body = $payload;
        }

        $json = json_decode($body, true);

        return is_array($json) && ($json['jsonrpc'] ?? null) === '2.0' ? $json : null;
    }

    /** Were we refused, rather than told the artifact is absent? */
    private function blockedAtEdge(array $r): bool
    {
        return ! isset($r['error']) && in_array($r['status'] ?? 0, self::EDGE_BLOCK_STATUSES, true);
    }

    private function checkBOT01(string $base): array
    {
        // Robots.txt is not the only "keep out" sign: a noindex/noai on the
        // homepage itself tells every agent to discard whatever it read.
        // Checked in every branch that would otherwise pass.
        $rootIssue = $this->rootRobotsIssue();

        $r = $this->fetched['robots'];
        if (isset($r['error'])) {
            return ['fail', 'robots.txt could not be fetched — '.$r['error']];
        }
        if ($r['status'] === 404) {
            if ($rootIssue !== null) {
                return ['fail', 'No robots.txt, but the homepage carries '.$rootIssue.' — AI agents are told not to index or use this store'];
            }

            return ['pass', 'No robots.txt — AI crawlers allowed by default (an explicit policy is better); no noindex/noai directives on the homepage'];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'The edge refused the request for robots.txt (HTTP '.$r['status'].') — the crawler policy cannot be read from outside'];
        }
        if ($r['status'] !== 200) {
            return ['fail', 'robots.txt answered HTTP '.$r['status']];
        }

        // HTTP 200 does not prove a robots.txt exists. Headless and SPA
        // storefronts routinely answer every path with the app shell, and
        // parsing that HTML as a policy yields "nothing is blocked" — which we
        // must never report as a deliberate allow. Crawlers do fall back to
        // allow-all here (RFC 9309 ignores unparseable lines), so the status
        // stays a pass; the verdict has to state what was really served.
        if (! $this->looksLikeRobotsTxt($r)) {
            if ($rootIssue !== null) {
                return ['fail', 'The homepage carries '.$rootIssue.' — AI agents are told not to index or use this store (and /robots.txt returns a web page rather than a policy)'];
            }

            return ['pass', 'No real robots.txt — /robots.txt returns a web page rather than a policy, so crawlers fall back to allowing everything. The same catch-all also hides sitemap.xml and llms.txt from them.'];
        }

        // A store may welcome a crawler at the root and still wall off every
        // product URL — equally invisible to a shopping agent, so it fails
        // just the same. The sampled product's own path (when one was found
        // in the sitemap or homepage — no extra fetch) joins the probes.
        $productPaths = self::PRODUCT_PATH_PROBES;
        $sampledUrl = $this->findProductUrl($base);
        if ($sampledUrl !== null && ($path = parse_url($sampledUrl, PHP_URL_PATH)) && $path !== '/') {
            $productPaths[] = $path;
        }

        $blocked = [];
        $pathBlocked = [];
        foreach (self::BOTS as $bot) {
            if ($this->robotsBlocks($r['body'], $bot, '/')) {
                $blocked[] = $bot;

                continue;
            }
            foreach ($productPaths as $path) {
                if ($this->robotsBlocks($r['body'], $bot, $path)) {
                    $pathBlocked[$bot][] = $path;
                }
            }
        }

        if ($blocked !== []) {
            return ['fail', 'robots.txt blocks '.implode(', ', $blocked)];
        }
        if ($pathBlocked !== []) {
            $paths = array_values(array_unique(array_merge(...array_values($pathBlocked))));

            return ['fail', sprintf(
                'robots.txt blocks product pages for %s (disallowed: %s) — those agents may read the homepage but never the catalog',
                implode(', ', array_keys($pathBlocked)),
                implode(', ', $paths),
            )];
        }
        if ($rootIssue !== null) {
            return ['fail', 'The homepage carries '.$rootIssue.' — AI agents are told not to index or use this store, whatever robots.txt allows'];
        }

        return ['pass', sprintf(
            'GPTBot, ClaudeBot, PerplexityBot and %d more AI crawlers may crawl the store and its product pages; no noindex/noai directives on the homepage',
            count(self::BOTS) - 3,
        )];
    }

    /**
     * Does the edge actually serve the agents robots.txt invites? A policy
     * file is a statement of intent; a CDN rule is what an agent meets, and
     * the gap between the two is a common cause of a store being absent from
     * AI answers while its owner believes it is open.
     *
     * GRANICA POMIARU: probe wysyła token User-Agenta z NASZEGO adresu, więc
     * odmowa dowodzi, że edge traktuje takiego wywołującego inaczej — nie
     * dowodzi, że odcina prawdziwego GPTBota. Sklep z weryfikacją botów
     * odrzuci podszywającego się i obsłuży crawlera z adresu zweryfikowanego.
     * Werdykt na fail nazywa obie możliwości; nie wolno mu przesądzić, bo
     * z zewnątrz nie ma czym.
     */
    private function checkAGENT01(string $base): array
    {
        $root = $this->fetched['root'];
        if (isset($root['error']) || ($root['status'] ?? 0) !== 200) {
            return ['na', 'The homepage did not answer with 200 for the scanner, so there is no baseline to compare an AI agent against'];
        }

        $blocked = [];
        $challenged = [];
        $unreachable = [];
        foreach (array_keys(self::AGENT_PROBES) as $bot) {
            $r = $this->fetched['agent_probe_'.$bot] ?? ['error' => 'not probed'];
            if (isset($r['error'])) {
                $unreachable[] = $bot;
            } elseif ($this->blockedAtEdge($r)) {
                $blocked[$bot] = $r['status'];
            } elseif ($this->looksLikeChallenge($r)) {
                $challenged[] = $bot;
            }
        }

        if ($blocked !== []) {
            // Co ZAOBSERWOWALIŚMY, nie co z tego wynika. Ten sam 403 mają dwie
            // różne przyczyny, a z zewnątrz nie da się ich rozdzielić:
            //  - reguła na User-Agenta („block AI bots"), która odcina też
            //    prawdziwego crawlera — sklep znika z odpowiedzi AI;
            //  - weryfikacja botów (Cloudflare Verified Bots), która odrzuca
            //    KAŻDEGO podszywającego się z niezweryfikowanego adresu i
            //    obsługuje prawdziwego GPTBota normalnie — czyli działa
            //    poprawnie i nic tu nie jest zepsute.
            // Werdykt musi nazwać obie, bo w przebiegu 2026-08-18 dotyczyło to
            // 64% próby i twierdzenie „blokujecie ChatGPT" byłoby dla części
            // sklepów zarzutem, który właściciel obali jednym kliknięciem.
            return ['fail', sprintf(
                'The homepage answers the scanner but refuses a caller announcing itself as %s (HTTP %s). Two settings look identical from outside: '
                .'a user-agent rule that also turns away the real crawler, or bot verification that would admit it from a verified address. '
                .'Worth checking which one is yours — the first removes the store from AI answers, the second does not',
                implode(', ', array_keys($blocked)),
                implode(', ', array_unique(array_map('strval', $blocked))),
            )];
        }
        if ($challenged !== []) {
            return ['fail', sprintf(
                'The homepage serves %s a bot challenge instead of the storefront — the agent gets an interstitial, not the catalog, which reads to it as a store with no products',
                implode(' and ', $challenged),
            )];
        }
        if (count($unreachable) === count(self::AGENT_PROBES)) {
            return ['na', 'The AI agent probes could not be completed, so the edge policy for AI agents could not be observed'];
        }

        $served = array_values(array_diff(array_keys(self::AGENT_PROBES), $unreachable));

        return ['pass', sprintf(
            'The edge serves the storefront to a caller announcing itself as %s exactly as it does to the scanner — nothing at the edge turns AI shopping agents away',
            implode(' and ', $served),
        )];
    }

    /**
     * A 200 that is not the storefront: an interstitial challenge page. Worth
     * separating from a 403, because a merchant reading their own analytics
     * sees a successful response and concludes agents are being served.
     */
    private function looksLikeChallenge(array $r): bool
    {
        foreach (($r['headers'] ?? []) as $name => $values) {
            if (strcasecmp((string) $name, 'cf-mitigated') === 0) {
                return true;
            }
        }

        return (bool) preg_match(
            '/just a moment\.\.\.|enable javascript and cookies to continue|checking your browser before|attention required! \| cloudflare/i',
            $r['body'] ?? '',
        );
    }

    /**
     * Is anything bounding the URL classes that turn a crawl into an outage?
     *
     * This is the check that has nothing to do with visibility and everything
     * to do with the store staying up. Catalog search and faceted navigation
     * expose a combinatorial URL space — every filter combination is a fresh,
     * uncacheable URL — and AI crawlers walk it in parallel, at a rate no
     * human catalog browser approaches. Bounding those two classes costs a
     * store nothing in AI visibility: products, categories and the feeds an
     * agent actually buys from stay open. That distinction is the whole
     * point, so the verdict has to make it rather than say "block bots".
     */
    private function checkCRAWL01(string $base): array
    {
        $r = $this->fetched['robots'];
        if (isset($r['error'])) {
            return ['fail', 'robots.txt could not be fetched, so nothing bounds how much of the store an AI crawler may enumerate — '.$r['error']];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'The edge refused the request for robots.txt (HTTP '.$r['status'].') — the crawl limits cannot be read from outside'];
        }
        if ($r['status'] === 404 || ! $this->looksLikeRobotsTxt($r)) {
            return ['fail', 'No robots.txt policy, so search results and every filter combination are open to unlimited crawling — this is the URL space behind AI-crawler load spikes. Products and categories should stay open; search and faceted URLs should not.'];
        }

        // Every AI crawler, not just the catch-all group: RFC 9309 gives a bot
        // with its own User-agent group that group ALONE, so a store whose
        // `*` block fences off search while `User-agent: GPTBot / Allow: /`
        // sits above it has fenced off nobody who actually generates the load.
        // Reporting that as bounded would be exactly backwards.
        $agents = array_values(array_unique(array_merge(['*'], self::BOTS)));
        $searchOpen = array_values(array_filter($agents, fn (string $a) => ! $this->robotsBoundsSearch($r['body'], $a)));
        $facetsOpen = array_values(array_filter($agents, fn (string $a) => ! $this->robotsBoundsQueryUrls($r['body'], $a)));

        // Zdanie werdyktu prowadzą KLASY URL-i, nie wyliczanka agentów —
        // poprzednia forma („leaves catalog search for every crawler without
        // its own rules, GPTBot, ClaudeBot and 10 more open to every crawler")
        // rozjeżdżała się gramatycznie i pozornie przeczyła BOT-01, gdy tamten
        // mówił, że ClaudeBot jest zablokowany na /catalog/. Agentów nazywamy
        // tylko wtedy, gdy fail dotyczy podzbioru (własne grupy omijają płot).
        $open = [];
        if ($searchOpen !== []) {
            $open[] = 'the infinite search space (/catalogsearch/, /search)'
                .(count($searchOpen) < count($agents) ? ' for '.$this->namedAgents($searchOpen).', whose own robots groups skip the fence,' : '');
        }
        if ($facetsOpen !== []) {
            $open[] = 'faceted navigation (query-string URLs such as ?price= or ?product_list_order=)'
                .(count($facetsOpen) < count($agents) ? ' for '.$this->namedAgents($facetsOpen) : '');
        }

        $crawlDelay = (bool) preg_match('/^\s*crawl-delay\s*:/im', $r['body']);

        if ($open !== []) {
            return ['fail', sprintf(
                '%s %s left open to everyone — a combinatorial URL space, each request a cache miss, walked in parallel by AI crawlers. %sBounding it costs no AI visibility: product and category pages stay open.',
                ucfirst(implode(' and ', $open)),
                count($open) > 1 ? 'are' : 'is',
                $crawlDelay ? 'A crawl-delay is declared, but the major AI crawlers do not honor it. ' : '',
            )];
        }

        return ['pass', sprintf(
            'robots.txt bounds catalog search and faceted URLs while leaving products and categories crawlable — the expensive URL space is closed to crawlers without costing AI visibility%s',
            $crawlDelay ? ', and a crawl-delay is declared (not honored by the major AI crawlers, so the Disallow rules are what does the work)' : '',
        )];
    }

    /**
     * Crawler names for a verdict: the merchant has to be able to act on this,
     * and a list of twelve tokens is not actionable. `*` is spelled out
     * because "every other crawler" is what it means to a reader who has not
     * memorised RFC 9309.
     *
     * @param  list<string>  $agents
     */
    private function namedAgents(array $agents): string
    {
        $labels = array_map(fn (string $a) => $a === '*' ? 'every crawler without its own rules' : $a, $agents);

        return count($labels) > 3
            ? implode(', ', array_slice($labels, 0, 3)).' and '.(count($labels) - 3).' more'
            : implode(' and ', $labels);
    }

    /** Does the group applying to $agent fence off catalog search? */
    private function robotsBoundsSearch(string $robots, string $agent): bool
    {
        foreach (self::SEARCH_PATH_PROBES as $path) {
            if ($this->robotsBlocks($robots, $agent, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the group applying to $agent cover query-string URLs? Faceted URLs
     * differ from their base page only in the query, which robotsBlocks()
     * cannot see (it compares paths) — so the rules that bound them
     * (`Disallow: /*?`) are recognised by shape, but still only within the one
     * group that governs this crawler.
     */
    private function robotsBoundsQueryUrls(string $robots, string $agent): bool
    {
        foreach ($this->robotsRulesFor($robots, $agent) ?? [] as [$field, $value]) {
            if ($field === 'disallow' && str_contains($value, '?')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A "do not index / do not use" directive on the root document itself:
     * an X-Robots-Tag response header or a robots meta tag carrying noindex
     * or noai. Returns a short description for the verdict, or null.
     */
    private function rootRobotsIssue(): ?string
    {
        $root = $this->fetched['root'];
        if (isset($root['error']) || ($root['status'] ?? 0) !== 200) {
            return null;
        }

        foreach (($root['headers'] ?? []) as $name => $values) {
            if (strcasecmp((string) $name, 'X-Robots-Tag') !== 0) {
                continue;
            }
            $joined = strtolower(implode(', ', array_map(static fn ($v) => (string) $v, (array) $values)));
            foreach (['noindex', 'noai'] as $directive) {
                if (str_contains($joined, $directive)) {
                    return 'an X-Robots-Tag "'.$directive.'" header';
                }
            }
        }

        if (preg_match_all('/<meta\b[^>]*>/i', $root['body'] ?? '', $m)) {
            foreach ($m[0] as $tag) {
                if (! preg_match('/name\s*=\s*["\']robots["\']/i', $tag)) {
                    continue;
                }
                if (! preg_match('/content\s*=\s*["\']([^"\']*)["\']/i', $tag, $c)) {
                    continue;
                }
                $content = strtolower($c[1]);
                foreach (['noindex', 'noai'] as $directive) {
                    if (str_contains($content, $directive)) {
                        return 'a robots meta tag with "'.$directive.'"';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Is this response actually a robots.txt, or the site's HTML shell served
     * from a catch-all route? An empty body counts: a zero-byte robots.txt is
     * a valid allow-all policy.
     */
    private function looksLikeRobotsTxt(array $r): bool
    {
        if (stripos($r['content_type'] ?? '', 'html') !== false) {
            return false;
        }

        $body = trim($r['body'] ?? '');
        if ($body === '') {
            return true;
        }
        if (preg_match('/^<(!doctype|html|\?xml)/i', $body)) {
            return false;
        }

        // A real policy carries at least one recognised directive.
        return (bool) preg_match('/^\s*(user-agent|disallow|allow|sitemap|crawl-delay)\s*:/im', $body);
    }

    private function checkLLMS01(string $base): array
    {
        $r = $this->fetched['llms'];
        if (isset($r['error'])) {
            return ['fail', 'Could not fetch /llms.txt — '.$r['error']];
        }
        if ($this->blockedAtEdge($r)) {
            return ['na', 'The edge refused the request for /llms.txt (HTTP '.$r['status'].') — we cannot tell whether one is published'];
        }
        // Ton „opportunity", nie zarzut: llms.txt jest opcjonalny (Lighthouse
        // liczy jego brak jako N/A) — werdykt mówi, co adresat zyskuje, a nie
        // czego „nie dopełnił". Status zostaje failem: check mierzy obecność.
        $body = trim($r['body'] ?? '');
        if ($r['status'] !== 200 || $body === '') {
            return ['fail', 'No /llms.txt yet (HTTP '.$r['status'].') — an optional file, but the one place arriving agents look first for what this store sells and where to start'];
        }
        if (str_starts_with(ltrim(strtolower($body)), '<!doctype') || str_starts_with(ltrim($body), '<html')) {
            return ['fail', '/llms.txt returns an HTML page, not plain text — agents looking for the directory get markup instead'];
        }

        // Same pass bar as before — the file exists and is text — but the
        // verdict says how much an agent actually gets out of it: a markdown
        // title, sections and links make it a document, not a placeholder.
        $hasTitle = (bool) preg_match('/^#\s+\S/m', $body);
        $sections = preg_match_all('/^##\s+\S/m', $body) ?: 0;
        $links = preg_match_all('/\[[^\]]+\]\([^)\s]+\)/', $body) ?: 0;
        $shape = ($hasTitle && ($sections > 0 || $links > 0)) ? 'structured' : 'minimal file';

        return ['pass', sprintf(
            '/llms.txt present (%d bytes of plain text) — %s: %s markdown title, %d section%s, %d link%s',
            strlen($body),
            $shape,
            $hasTitle ? 'has a' : 'no',
            $sections,
            $sections === 1 ? '' : 's',
            $links,
            $links === 1 ? '' : 's',
        )];
    }

    private function checkFEED01(string $base): array
    {
        $product = $this->sampledProduct($base);
        if (isset($product['na'])) {
            return ['na', $product['na']];
        }
        if (isset($product['fail'])) {
            return ['fail', $product['fail']];
        }

        $products = $this->sampledProducts($base);
        $scores = array_map($this->scoreProduct(...), $products);
        $pointsPer = array_column($scores, 'points');
        $points = (int) round(array_sum($pointsPer) / count($pointsPer));

        $missing = array_values(array_unique(array_merge(...array_column($scores, 'missing'))));
        $invalid = array_values(array_unique(array_merge(...array_column($scores, 'invalid'))));

        $verdict = sprintf(
            '%d of %d weighted points for agent-expected product attributes (pass mark: %d)%s',
            $points,
            self::FEED_MAX_POINTS,
            self::FEED_PASS_MARK,
            count($products) > 1 ? ', averaged across '.count($products).' sampled products' : '',
        );
        if ($missing !== []) {
            $verdict .= ' — critical attributes missing: '.implode(', ', $missing);
        }
        if ($invalid !== []) {
            $verdict .= ($missing !== [] ? '; ' : ' — ').'invalid values: '.implode('; ', $invalid);
        }

        // Three samples exist to catch exactly this: one showcase product
        // with complete data does not make a sellable catalog.
        $best = max($pointsPer);
        $worst = min($pointsPer);
        if (count($pointsPer) > 1 && $best > 0 && ($best - $worst) / $best > 0.3) {
            $verdict .= sprintf(' — inconsistent catalog: the best sampled product scores %d, the worst %d', $best, $worst);
        }

        return [$points >= self::FEED_PASS_MARK ? 'pass' : 'fail', $verdict];
    }

    /**
     * Weighted score for one product node: critical attributes ×2, the rest
     * ×1, and an attribute whose value would mislead an agent (bad GTIN
     * checksum, non-numeric price, expired priceValidUntil…) earns nothing.
     *
     * @return array{points:int, missing:list<string>, invalid:list<string>}
     */
    private function scoreProduct(array $data): array
    {
        $points = 0;
        $missing = [];
        $invalid = [];
        foreach (self::PRODUCT_ATTRIBUTES as $attr) {
            $critical = in_array($attr, self::FEED_CRITICAL_ATTRIBUTES, true);
            if (! $this->productHas($data, $attr)) {
                if ($critical) {
                    $missing[] = $attr;
                }

                continue;
            }
            $problem = $this->attributeValueProblem($data, $attr);
            if ($problem !== null) {
                $invalid[] = $attr.' ('.$problem.')';

                continue;
            }
            $points += $critical ? 2 : 1;
        }

        return ['points' => $points, 'missing' => $missing, 'invalid' => $invalid];
    }

    /**
     * Value-level validation for the attributes agents actually compute on.
     * Returns a short reason when the value would mislead, or null.
     */
    private function attributeValueProblem(array $product, string $attr): ?string
    {
        if ($attr === 'gtin') {
            $value = '';
            foreach (['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'] as $g) {
                if (! empty($product[$g])) {
                    $value = (string) $product[$g];
                    break;
                }
            }

            return self::validGtin($value) ? null : 'invalid GS1 check digit';
        }

        if (! str_starts_with($attr, 'offers.')) {
            return null;
        }

        $value = $this->offerValue($product, $attr);

        return match ($attr) {
            // Parenthesised whole: consecutive ternary arms in one match read
            // as a chained ternary to static analysis, which PHP 8 forbids.
            'offers.price' => ((is_numeric($n = str_replace(',', '.', trim((string) $value))) && (float) $n > 0)
                ? null : 'not a number greater than zero'),
            'offers.availability' => ((is_string($value) && str_contains(strtolower($value), 'schema.org'))
                ? null : 'not a schema.org availability URL'),
            'offers.priceValidUntil' => match (true) {
                ! is_string($value), ($ts = strtotime($value)) === false => 'not a parseable date',
                $ts < strtotime('today') => 'expired on '.date('Y-m-d', $ts),
                default => null,
            },
            default => null,
        };
    }

    /** The first non-empty value of a dotted offers.* attribute, or null. */
    private function offerValue(array $product, string $attribute): mixed
    {
        [$parent, $child] = explode('.', $attribute, 2);
        $offers = $product[$parent] ?? null;
        if ($offers === null) {
            return null;
        }
        foreach (array_is_list($offers) ? $offers : [$offers] as $offer) {
            if (is_array($offer) && ! empty($offer[$child])) {
                return $offer[$child];
            }
        }

        return null;
    }

    /**
     * GS1 mod-10 checksum over an 8/12/13/14-digit GTIN. Public because it
     * is a fact about the world, not about this scanner — and tested as one.
     */
    public static function validGtin(string $value): bool
    {
        $value = trim($value);
        if (! preg_match('/^\d{8}$|^\d{12,14}$/', $value)) {
            return false;
        }
        $check = (int) $value[strlen($value) - 1];
        $body = substr($value, 0, -1);
        $sum = 0;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            // ×3 on the rightmost body digit, alternating leftwards.
            $sum += ((int) $body[$i]) * ((($len - 1 - $i) % 2 === 0) ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    private function checkSCHEMA01(string $base): array
    {
        $product = $this->sampledProduct($base);
        if (isset($product['na'])) {
            return ['na', $product['na']];
        }
        if (isset($product['fail'])) {
            return ['fail', $product['fail']];
        }

        $data = $product['data'];
        $hasOffer = $this->productHas($data, 'offers.price') || isset($data['offers']);
        $hasRating = isset($data['aggregateRating']);
        if (! $hasOffer) {
            return ['fail', 'Product JSON-LD found but without an Offer (price/availability)'];
        }

        return ['pass', 'Product and Offer JSON-LD present'.($hasRating ? ', with AggregateRating' : ' (no AggregateRating)')];
    }

    /**
     * Find an MCP endpoint URL advertised anywhere in the UCP manifest:
     * an "mcp"-named key holding a URL, or any URL containing /mcp.
     */
    private function findMcpUrl(array $json): ?string
    {
        // A conforming profile says exactly where MCP lives: a service binding
        // whose transport is "mcp". Read that first — guessing from key names
        // is the fallback for manifests that predate the standard.
        foreach ($json['ucp']['services'] ?? [] as $bindings) {
            foreach (is_array($bindings) ? $bindings : [] as $binding) {
                if (is_array($binding)
                    && ($binding['transport'] ?? null) === 'mcp'
                    && is_string($binding['endpoint'] ?? null)
                    && preg_match('#^https?://#i', $binding['endpoint'])) {
                    return $binding['endpoint'];
                }
            }
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveArrayIterator($json));
        foreach ($iterator as $key => $value) {
            if (! is_string($value) || ! preg_match('#^https?://#i', $value)) {
                continue;
            }
            // "spec" and "schema" point at the standard's own documents, and
            // the UCP MCP binding is documented at a URL ending in /mcp/ —
            // guessing by path would have us POST a handshake at ucp.dev.
            if (is_string($key) && in_array(strtolower($key), ['spec', 'schema'], true)) {
                continue;
            }
            if (preg_match('#^https?://(www\.)?ucp\.dev/#i', $value)) {
                continue;
            }
            if ((is_string($key) && stripos($key, 'mcp') !== false) || preg_match('#/mcp(/|$|\?)#i', $value)) {
                return $value;
            }
        }

        return null;
    }

    // ── Sampling and parsing helpers ─────────────────────────────────────

    /**
     * Locate and fetch one product page, honouring the target's robots.txt
     * for our own user agent. Memoized. Returns ['data' => productArray] or
     * ['na' => reason] or ['fail' => reason].
     */
    private function sampledProduct(string $base): array
    {
        if (isset($this->fetched['product_result'])) {
            return $this->fetched['product_result'];
        }

        $result = $this->resolveSampledProduct($base);

        return $this->fetched['product_result'] = $result;
    }

    private function resolveSampledProduct(string $base): array
    {
        // A Product on the homepage already satisfies the sampling need.
        $root = $this->fetched['root'];
        if (! isset($root['error'])) {
            $product = $this->firstProduct($this->jsonLd($root['body'] ?? ''));
            if ($product !== null) {
                return ['data' => $product];
            }
        }

        // A candidate is only ever disproved by fetching it, so one category
        // page at the front of the list must not decide the check. Try a few,
        // and let the wall clock — not a count of one — be the stopping rule.
        $hint = $this->fetched['product_url_hint'] ?? null;
        $candidates = $hint !== null
            ? [$hint]
            : $this->findProductUrls($base, self::PRIMARY_PRODUCT_ATTEMPTS);

        if ($candidates === []) {
            // Failing to find a product has two very different causes, and
            // collapsing them into "not applicable" understates the worst case:
            // a client-rendered storefront hides a real catalog behind JS, so
            // an agent that does not run JS sees nothing at all. That is the
            // finding, not an inapplicable check. A server-rendered page with
            // genuinely no products (a brochure site) stays N/A.
            $root = $this->fetched['root'];

            // Only a page the server actually served can be called client-rendered.
            // A challenge page, an error page or a redirect stub is short for
            // reasons that have nothing to do with the storefront, and saying
            // otherwise puts a confident false statement in front of the buyer.
            if (! isset($root['error']) && ($root['status'] ?? 0) !== 200) {
                return ['na' => 'The homepage answered HTTP '.$root['status'].', so no product page could be sampled'];
            }

            if (! isset($root['error']) && $this->looksClientRendered($root['body'] ?? '')) {
                return ['fail' => 'No product data without JavaScript — the storefront renders client-side, so every URL returns the same empty shell to an agent that does not execute JS'];
            }

            return ['na' => 'No product catalog detected — check not applicable for this domain'];
        }

        // A failure is only recorded once we are holding a page that really is
        // a product page. Candidates now include URLs that merely appear in the
        // sitemap, so a category listing or a brochure page can land here, and
        // neither says anything about the merchant's product markup.
        $disallowed = 0;
        $lastFailure = null;

        foreach ($candidates as $candidate) {
            if (! $this->robotsAllowsSampling($candidate)) {
                $disallowed++;

                continue;
            }

            if ($this->overBudget()) {
                return ['na' => sprintf(
                    'Not measured — the %d-second scan budget ran out before a product page could be sampled',
                    $this->budget(),
                )];
            }

            $r = $this->http->get($candidate);
            if (isset($r['error'])) {
                $lastFailure = ['fail' => 'Sampled product page unreachable — '.$r['error']];

                continue;
            }

            $product = $this->firstProduct($this->jsonLd($r['body']));
            if ($product === null) {
                // "No Product JSON-LD" is only a finding about the STORE if the
                // page we landed on is genuinely a product page. A category URL
                // is indistinguishable from a product URL by shape alone, so
                // without this the scanner told merchants their PDPs were
                // unmarked while holding a category listing — a false claim
                // they can check in one click, on the artifact meant to earn
                // trust. Look for what a product page carries regardless of
                // JSON-LD; anything else just means keep looking.
                if ($this->looksLikeProductPage($r['body'])) {
                    $lastFailure = ['fail' => 'Sampled product page carries no Product JSON-LD'];
                }

                continue;
            }

            $this->fetched['product_url'] = $candidate;

            return ['data' => $product];
        }

        if ($disallowed > 0 && $lastFailure === null) {
            return ['na' => 'robots.txt disallows sampling product pages — respected'];
        }

        return $lastFailure ?? ['na' => 'No product page could be identified — check not applicable for this domain'];
    }

    /** May our own user agent fetch this URL, per the target's robots.txt? */
    private function robotsAllowsSampling(string $url): bool
    {
        $robots = $this->fetched['robots'];
        if (isset($robots['error']) || ($robots['status'] ?? 0) !== 200) {
            return true;
        }
        $path = parse_url($url, PHP_URL_PATH) ?: '/';

        return ! $this->robotsBlocks($robots['body'], 'ExpandingWebAgentReadiness', $path)
            && ! $this->robotsBlocks($robots['body'], '*', $path);
    }

    /**
     * Up to FEED_MAX_PRODUCTS product nodes for FEED-01, the primary sample
     * first. At most two GETs beyond the primary sampling (the fetch budget's
     * "+2"), each honouring robots.txt and the wall clock; when only one
     * product is reachable this degrades to exactly the old behaviour.
     *
     * @return list<array>
     */
    private function sampledProducts(string $base): array
    {
        $primary = $this->sampledProduct($base);
        if (! isset($primary['data'])) {
            return [];
        }
        if (! isset($this->fetched['extra_products'])) {
            $extra = [];
            $attempts = 0;
            foreach ($this->findProductUrls($base, self::FEED_MAX_PRODUCTS + 1) as $url) {
                if (count($extra) >= self::FEED_MAX_PRODUCTS - 1 || $attempts >= 2) {
                    break;
                }
                if ($url === ($this->fetched['product_url'] ?? null)) {
                    continue;
                }
                if ($this->overBudget()) {
                    break;
                }
                if (! $this->robotsAllowsSampling($url)) {
                    continue;
                }
                $attempts++;
                $r = $this->http->get($url);
                if (isset($r['error']) || ($r['status'] ?? 0) !== 200) {
                    continue;
                }
                $product = $this->firstProduct($this->jsonLd($r['body']));
                if ($product !== null) {
                    $extra[] = $product;
                }
            }
            $this->fetched['extra_products'] = $extra;
        }

        return array_merge([$primary['data']], $this->fetched['extra_products']);
    }

    private function findProductUrl(string $base): ?string
    {
        return $this->fetched['product_url_hint']
            ?? $this->findProductUrls($base, 1)[0]
            ?? null;
    }

    /**
     * Up to $limit distinct product-looking URLs, sitemap first, homepage
     * links as the fallback, best candidate first.
     *
     * @return list<string>
     */
    private function findProductUrls(string $base, int $limit): array
    {
        // Pattern matches first, then everything else the sitemap lists.
        // A hard filter on URL shape was silently fatal: Magento's product
        // URL suffix is configurable and plenty of large stores drop it, so
        // a catalog of /maquillaje/lujo-style URLs matched nothing and the
        // check reported "no catalog" about a store with 40,000 products.
        $matched = [];
        $others = [];
        foreach ($this->sitemapLocs($base) as $loc) {
            $this->looksLikeProductUrl($loc) ? $matched[] = $loc : $others[] = $loc;
        }
        $urls = array_merge($this->rankProductCandidates($matched), $this->rankProductCandidates($others));

        // Homepage links also carry Magento's default product URL shape
        // (/some-product-name.html). Matching only /product/-style paths here
        // meant the fallback could not help the majority of Magento stores,
        // which is precisely when it is needed.
        $root = $this->fetched['root'];
        $fromHomepage = [];
        if (! isset($root['error']) && preg_match_all('/href=["\']([^"\']+)["\']/i', $root['body'] ?? '', $m)) {
            foreach ($m[1] as $href) {
                if (! $this->looksLikeProductUrl($href)) {
                    continue;
                }
                $resolved = (string) UriResolver::resolve(new Uri($base.'/'), new Uri($href));
                // Only the store's own pages: a homepage links out to
                // marketplaces and social profiles, and sampling one of
                // those would report a stranger's markup as the merchant's.
                if ($this->isSameSite($resolved, $base)) {
                    $fromHomepage[] = $resolved;
                }
            }
        }

        // Sitemap order is preserved: it is ranked already, and re-ranking the
        // merged list would drop pattern-matched URLs back among the rest.
        $urls = array_merge($urls, $this->rankProductCandidates($fromHomepage));

        return array_slice(array_values(array_unique($urls)), 0, $limit);
    }

    /**
     * Does this URL look like a product page rather than a category, a CMS
     * page or an account screen? A preference, never a filter — Magento's
     * product URL suffix is configurable and large stores routinely drop it.
     */
    private function looksLikeProductUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';

        if (preg_match('#/(blog|news|about|contact|customer|account|checkout|cart|wishlist|login|search|catalogsearch|media|static)(/|$)#i', $path)) {
            return false;
        }

        return (bool) preg_match('#/(product|produkt|p)/|/products/|\.html($|\?)#i', $url);
    }

    /**
     * Is this HTML a product page, judged WITHOUT the JSON-LD whose absence
     * is the thing under test? Three independent signals, any one of which a
     * category listing does not carry:
     *
     *  - Magento's own add-to-cart form (`/checkout/cart/add/`), which is on
     *    every product page of every Magento theme and on no category page;
     *  - `og:type` of product, the Open Graph convention for a PDP;
     *  - schema.org/Product as microdata or RDFa — structured data that is
     *    present but not in the JSON-LD form the check asks for, which is a
     *    real and reportable finding rather than a missed sample.
     */
    private function looksLikeProductPage(string $html): bool
    {
        return (bool) preg_match(
            '#/checkout/cart/add/|property=["\']og:type["\']\s+content=["\']product|content=["\']product["\']\s+property=["\']og:type|(itemtype|typeof)=["\'][^"\']*schema\.org/Product#i',
            $html,
        );
    }

    /**
     * Same site, treating www and the scheme as noise — a store reached at
     * the bare domain routinely declares its sitemap as https://www.… and
     * sometimes still as http://. Comparing the full base string rejected
     * both, which is how the robots.txt fallback missed the stores it exists
     * for. Registrable host must still match exactly: this is what keeps the
     * scanner from following a target's text to somebody else's server.
     */
    private function isSameSite(string $url, string $base): bool
    {
        $host = fn (string $u) => preg_replace('/^www\./i', '', strtolower(parse_url($u, PHP_URL_HOST) ?: ''));

        $urlHost = $host($url);

        return $urlHost !== '' && $urlHost === $host($base);
    }

    /**
     * Best-first ordering of candidate product URLs.
     *
     * A category slug is short and generic ("bags-packs"); a product slug
     * carries the model and often a SKU ("mens-taclite-pro-ripstop-pant-74273").
     * Sitemaps list categories first, so taking the first match sampled a
     * category, found no Product JSON-LD and sank the check on stores whose
     * catalog was right there in the same file. Longest slug first is a cheap
     * proxy for "most product-like", and every pick is still proved or
     * disproved by fetching it.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function rankProductCandidates(array $urls): array
    {
        $urls = array_values(array_unique($urls));

        $slug = function (string $url): int {
            $path = parse_url($url, PHP_URL_PATH) ?: '/';
            $last = basename(rtrim($path, '/'));

            return mb_strlen(preg_replace('/\.(html?|php)$/i', '', $last) ?? $last);
        };

        usort($urls, fn (string $a, string $b) => $slug($b) <=> $slug($a));

        return $urls;
    }

    /**
     * Every <loc> we can reach from the store's sitemap, following one level
     * of <sitemapindex> and falling back to the location robots.txt declares.
     * See SITEMAP_MAX_FETCHES for why each hop exists. Memoised: several
     * checks ask for product URLs and the store should be fetched once.
     *
     * @return list<string>
     */
    private function sitemapLocs(string $base): array
    {
        if (isset($this->fetched['sitemap_locs'])) {
            return $this->fetched['sitemap_locs'];
        }

        $budget = self::SITEMAP_MAX_FETCHES;
        $document = null;

        if ($this->isXmlSitemap($this->fetched['sitemap'])) {
            $document = $this->fetched['sitemap']['body'];
        } else {
            foreach ($this->robotsSitemapUrls($base) as $declared) {
                if ($budget <= 0 || $this->overBudget()) {
                    break;
                }
                $budget--;
                $response = $this->http->get($declared);
                if ($this->isXmlSitemap($response)) {
                    $document = $response['body'];
                    break;
                }
            }
        }

        if ($document === null) {
            return $this->fetched['sitemap_locs'] = [];
        }

        $locs = $this->locsIn($document);

        if (preg_match('#<sitemapindex#i', $document)) {
            $children = $locs;
            $locs = [];
            // A child sitemap naming "product" is worth trying before one
            // naming "category" or "cms" — but the name is a hint, not a
            // guarantee, so an unnamed child is still tried.
            usort($children, fn (string $a, string $b) => $this->sitemapChildRank($b) <=> $this->sitemapChildRank($a));

            foreach ($children as $child) {
                if ($budget <= 0 || $this->overBudget()) {
                    break;
                }
                $budget--;
                $response = $this->http->get($child);
                if ($this->isXmlSitemap($response) && ! preg_match('#<sitemapindex#i', $response['body'])) {
                    $locs = $this->locsIn($response['body']);
                    break;
                }
            }
        }

        return $this->fetched['sitemap_locs'] = $locs;
    }

    private function sitemapChildRank(string $url): int
    {
        return match (true) {
            (bool) preg_match('#product#i', $url) => 2,
            (bool) preg_match('#categor|cms|page|post|blog#i', $url) => 0,
            default => 1,
        };
    }

    /** @param  array<string, mixed>  $response */
    private function isXmlSitemap(array $response): bool
    {
        return ! isset($response['error'])
            && ($response['status'] ?? 0) === 200
            && is_string($response['body'] ?? null)
            && (bool) preg_match('#<(urlset|sitemapindex)#i', $response['body']);
    }

    /** @return list<string> */
    private function locsIn(string $xml): array
    {
        if (! preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $xml, $m)) {
            return [];
        }

        return array_values(array_map('html_entity_decode', $m[1]));
    }

    /**
     * Sitemap locations declared in robots.txt, restricted to the store's own
     * origin — robots.txt is attacker-controlled input for our purposes, and
     * a scanner that follows it off-host would fetch a stranger's URL on the
     * merchant's behalf.
     *
     * @return list<string>
     */
    private function robotsSitemapUrls(string $base): array
    {
        $robots = $this->fetched['robots'];
        if (isset($robots['error']) || ($robots['status'] ?? 0) !== 200 || ! is_string($robots['body'] ?? null)) {
            return [];
        }

        if (! preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $robots['body'], $m)) {
            return [];
        }

        $urls = [];
        foreach ($m[1] as $url) {
            // Declared over https where we can: the store is reached over
            // https, and a scheme downgrade taken from the target's own text
            // is not a hop this scanner should make on a merchant's behalf.
            $url = preg_replace('#^http://#i', 'https://', $url) ?? $url;
            if ($this->isSameSite($url, $base)) {
                $urls[] = $url;
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, self::SITEMAP_MAX_FETCHES);
    }

    /**
     * Does this page ship its content from the server, or only an app shell?
     * Measured on visible text with script, style and template blocks removed.
     * The two populations are far apart in practice — a headless PWA shell
     * lands near 200 characters, a server-rendered storefront in the
     * thousands — so the threshold does not need to be finely tuned.
     */
    private function looksClientRendered(string $html): bool
    {
        if (trim($html) === '') {
            return false;
        }

        $stripped = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $stripped = preg_replace('#<!--.*?-->#s', ' ', $stripped) ?? $stripped;
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($stripped)) ?? '');

        return mb_strlen($text) < self::SERVER_RENDERED_MIN_CHARS;
    }

    /** @return list<array> decoded JSON-LD nodes, @graph flattened */
    private function jsonLd(string $html): array
    {
        $nodes = [];
        if (! preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m)) {
            return $nodes;
        }
        foreach ($m[1] as $blob) {
            $decoded = json_decode(trim($blob), true);
            if (! is_array($decoded)) {
                continue;
            }
            $items = array_is_list($decoded) ? $decoded : [$decoded];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (isset($item['@graph']) && is_array($item['@graph'])) {
                    foreach ($item['@graph'] as $node) {
                        if (is_array($node)) {
                            $nodes[] = $node;
                        }
                    }
                } else {
                    $nodes[] = $item;
                }
            }
        }

        return $nodes;
    }

    private function firstProduct(array $nodes): ?array
    {
        foreach ($nodes as $node) {
            $type = $node['@type'] ?? null;
            $types = is_array($type) ? $type : [$type];
            if (in_array('Product', $types, true) || in_array('ProductGroup', $types, true)) {
                return $node;
            }
        }

        return null;
    }

    private function productHas(array $product, string $attribute): bool
    {
        if (! str_contains($attribute, '.')) {
            if ($attribute === 'gtin') {
                foreach (['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'] as $g) {
                    if (! empty($product[$g])) {
                        return true;
                    }
                }

                return false;
            }

            return ! empty($product[$attribute]);
        }

        [$parent, $child] = explode('.', $attribute, 2);
        $offers = $product[$parent] ?? null;
        if ($offers === null) {
            return false;
        }
        $offers = array_is_list($offers) ? $offers : [$offers];
        foreach ($offers as $offer) {
            if (is_array($offer) && ! empty($offer[$child])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Minimal robots.txt evaluation: does the group applying to $agent
     * disallow $path? Longest-match wins between Allow and Disallow.
     */
    private function robotsBlocks(string $robots, string $agent, string $path): bool
    {
        $rules = $this->robotsRulesFor($robots, $agent);
        if ($rules === null) {
            return false;
        }

        $verdict = false;
        $longest = -1;
        foreach ($rules as [$field, $value]) {
            if ($value === '' && $field === 'disallow') {
                continue; // empty Disallow = allow all
            }
            $prefix = rtrim($value, '*');
            if ($value !== '' && str_starts_with($path, $prefix) && strlen($prefix) > $longest) {
                $longest = strlen($prefix);
                $verdict = $field === 'disallow';
            }
        }

        return $verdict;
    }

    /**
     * The rules of the one group that applies to $agent, or null when the file
     * has nothing for it. RFC 9309: a crawler obeys the most specific matching
     * group and IGNORES `*` entirely once it has its own — which is why this
     * returns a single group rather than a merge.
     *
     * @return list<array{0:string,1:string}>|null
     */
    private function robotsRulesFor(string $robots, string $agent): ?array
    {
        $groups = [];
        $currentAgents = [];
        $expectingAgents = true;
        foreach (preg_split('/\r\n|\r|\n/', $robots) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line) ?? '');
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'user-agent') {
                if (! $expectingAgents) {
                    $currentAgents = [];
                }
                $expectingAgents = true;
                $currentAgents[] = strtolower($value);
                foreach ($currentAgents as $a) {
                    $groups[$a] ??= [];
                }
            } elseif (in_array($field, ['allow', 'disallow'], true)) {
                $expectingAgents = false;
                foreach ($currentAgents as $a) {
                    $groups[$a][] = [$field, $value];
                }
            }
        }

        $agentKey = strtolower($agent);
        foreach ($groups as $name => $groupRules) {
            if ($name !== '*' && str_contains($agentKey, $name)) {
                return $groupRules;
            }
        }

        return $groups['*'] ?? null;
    }

    private function baseUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = $parts['host'] ?? $parts['path'] ?? '';
        $scheme = $parts['scheme'] ?? 'https';

        return strtolower($scheme).'://'.strtolower($host);
    }

    private function overBudget(): bool
    {
        return (microtime(true) - $this->startedAt) > $this->budget();
    }

    private function budget(): float
    {
        return $this->budgetOverride ?? static::BUDGET_SECONDS;
    }
}
