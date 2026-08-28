<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\ViewModel;

use ExpandingWeb\AgentReadiness\Model\Config;
use ExpandingWeb\AgentReadiness\Model\ScanRepository;
use ExpandingWeb\AgentReadiness\Model\Tracking\HitLogger;
use Magento\Framework\View\Element\Block\ArgumentInterface;

/**
 * Everything the dashboard template renders: the latest self-scan with its
 * eight verdicts, and the agent-traffic counters over 7/30/90-day windows.
 */
class Dashboard implements ArgumentInterface
{
    /** Trailing windows shown in the agent-traffic cards. */
    public const WINDOWS = [7, 30, 90];

    /** Days of daily history behind each traffic-card sparkline. */
    public const SPARK_DAYS = 14;

    /**
     * How much a failing check costs, in the dashboard's three-step scale.
     * Critical: agents cannot reach the store at all. Warning: they reach it
     * but read it badly. Info: an optional artifact is missing.
     */
    private const SEVERITY = [
        'UCP-01' => 'warning',
        'MCP-01' => 'critical',
        'BOT-01' => 'critical',
        'AGENT-01' => 'critical',
        'CRAWL-01' => 'warning',
        'LLMS-01' => 'info',
        'FEED-01' => 'warning',
        'SCHEMA-01' => 'warning',
    ];

    /**
     * The latest scan row, memoised for the whole render.
     *
     * @var ?array
     */
    private ?array $latestScan = null;

    /**
     * Whether the latest scan has been looked up — null is a real answer (no scan yet).
     *
     * @var bool
     */
    private bool $latestScanLoaded = false;

    /** @var array<int, array<string, int>> */
    private array $traffic = [];

    /**
     * Constructor.
     *
     * @param ScanRepository $scans
     * @param HitLogger $hits
     * @param Config $config
     */
    public function __construct(
        private readonly ScanRepository $scans,
        private readonly HitLogger $hits,
        private readonly Config $config
    ) {
    }

    // ── Latest scan ──────────────────────────────────────────────────────

    /**
     * Latest scan.
     *
     * @return array{scan_id:int,created_at:string,passed:int,applicable:int,results:?list<array>,error:?string}|null
     */
    public function latestScan(): ?array
    {
        if (!$this->latestScanLoaded) {
            $this->latestScan = $this->scans->latest();
            $this->latestScanLoaded = true;
        }

        return $this->latestScan;
    }

    /**
     * Presentation-only metadata for dashboard check rows.
     *
     * Stored scan payloads stay untouched: long scanner verdicts remain the technical source of truth and are only
     * folded in the template.
     *
     * @param array $result Stored scan row.
     * @return array{id: string, name: string|\Stringable, status: string, severity: string,
     *               verdict: string|\Stringable, detail: string}
     */
    public function checkPresentation(array $result): array
    {
        $id = trim((string)($result['id'] ?? ''));
        $status = trim((string)($result['status'] ?? ''));
        $fallbackName = trim((string)($result['name'] ?? '')) ?: ($id !== '' ? $id : 'Unnamed check');

        return [
            'id' => $id !== '' ? $id : '—',
            'name' => $this->checkName($id, $fallbackName),
            'status' => $status,
            'severity' => self::SEVERITY[$id] ?? 'info',
            'verdict' => $this->shortVerdict($id, $status),
            'detail' => trim((string)($result['verdict'] ?? '')),
        ];
    }

    /**
     * Plain-language check name, translated; the stored scanner name is the fallback.
     *
     * @param string $id Check id, e.g. UCP-01.
     * @param string $fallbackName Name recorded by the scanner.
     */
    private function checkName(string $id, string $fallbackName): string|\Stringable
    {
        return match ($id) {
            'UCP-01' => __('/.well-known/ucp profile conforming to UCP'),
            'MCP-01' => __('Advertised MCP endpoint reachable'),
            'BOT-01' => __('robots.txt policy for AI shopping crawlers'),
            'AGENT-01' => __('AI agent user-agents served at the edge'),
            'CRAWL-01' => __('Crawl limits on search and faceted URLs'),
            'LLMS-01' => __('/llms.txt present'),
            'FEED-01' => __('Product structured data completeness (25+ agent attributes)'),
            'SCHEMA-01' => __('Product, Offer, AggregateRating JSON-LD on a product page'),
            default => $fallbackName !== '' ? $fallbackName : __('Unnamed check'),
        };
    }

    /**
     * Short merchant-facing verdict for a check in a given state.
     *
     * @param string $id Check id.
     * @param string $status pass | fail | warning | na.
     */
    private function shortVerdict(string $id, string $status): string|\Stringable
    {
        return match ($id . ':' . $status) {
            'UCP-01:pass' => __('Profile is valid'),
            'UCP-01:fail' => __('Profile missing or invalid'),
            'UCP-01:na' => __('Profile not assessed'),
            'MCP-01:pass' => __('Agent tool endpoint responds'),
            'MCP-01:fail' => __('Agent tool endpoint unreachable'),
            'MCP-01:na' => __('Agent tool endpoint not assessed'),
            'BOT-01:pass' => __('Crawlers can enter'),
            'BOT-01:fail' => __('Crawlers are blocked'),
            'BOT-01:na' => __('Crawler policy not assessed'),
            'AGENT-01:pass' => __('Edge serves AI agents'),
            'AGENT-01:fail' => __('Edge turns AI agents away'),
            'AGENT-01:na' => __('Edge behaviour not assessed'),
            'CRAWL-01:pass' => __('Crawl space is bounded'),
            'CRAWL-01:fail' => __('Crawl space is unbounded'),
            'CRAWL-01:na' => __('Crawl limits not assessed'),
            'LLMS-01:pass' => __('AI guide is published'),
            'LLMS-01:fail' => __('AI guide is missing'),
            'LLMS-01:na' => __('AI guide not assessed'),
            'FEED-01:pass' => __('Product data is readable'),
            'FEED-01:fail' => __('Product data is incomplete'),
            'FEED-01:na' => __('Product data not assessed'),
            'SCHEMA-01:pass' => __('Product schema is readable'),
            'SCHEMA-01:fail' => __('Product schema is broken'),
            'SCHEMA-01:na' => __('Product schema not assessed'),
            default => match ($status) {
                'pass' => __('Looks good'),
                'fail' => __('Needs attention'),
                'warning' => __('Review recommended'),
                'na' => __('Not applicable'),
                default => __('Not assessed yet'),
            },
        };
    }

    /**
     * Percentage of applicable checks passing in the latest scan, or null without one.
     *
     * @return ?int
     */
    public function scorePercent(): ?int
    {
        $scan = $this->latestScan();
        if (!$scan || !empty($scan['error']) || (int)($scan['applicable'] ?? 0) === 0) {
            return null;
        }

        return (int)round(100 * (int)$scan['passed'] / (int)$scan['applicable']);
    }

    /**
     * Good | warn | bad — drives the hero card colour.
     *
     * @return string
     */
    public function scoreLevel(): string
    {
        $pct = $this->scorePercent();

        return match (true) {
            $pct === null => 'warn',
            $pct >= 100 => 'good',
            $pct >= 70 => 'warn',
            default => 'bad',
        };
    }

    // ── Agent traffic ────────────────────────────────────────────────────

    /**
     * Traffic.
     *
     * @param int $days
     * @return array<string,int> agent => hits for a trailing window
     */
    public function traffic(int $days): array
    {
        return $this->traffic[$days] ??= $this->hits->totals($days);
    }

    /**
     * Agents seen in the widest window, busiest first.
     *
     * @return list<string>
     */
    public function seenAgents(): array
    {
        return array_keys($this->traffic(max(self::WINDOWS)));
    }

    /**
     * Traffic cards.
     *
     * One card per agent: trailing-30 total, delta vs the previous 30 days
     * (null when the previous window is empty — "new", not "+∞%"), and a
     * zero-filled daily series for the sparkline.
     *
     * @return list<array{agent:string,total30:int,total7:int,total90:int,delta_pct:?int,spark:list<int>}>
     */
    public function trafficCards(): array
    {
        $previous = $this->hits->totalsBetween(60, 30);
        $series = $this->hits->dailySeries(self::SPARK_DAYS);

        $cards = [];
        foreach ($this->seenAgents() as $agent) {
            $now = (int)($this->traffic(30)[$agent] ?? 0);
            $before = (int)($previous[$agent] ?? 0);
            $cards[] = [
                'agent' => $agent,
                'total30' => $now,
                'total7' => (int)($this->traffic(7)[$agent] ?? 0),
                'total90' => (int)($this->traffic(90)[$agent] ?? 0),
                'delta_pct' => $before > 0 ? (int)round(100 * ($now - $before) / $before) : null,
                'spark' => $series['agents'][$agent] ?? array_fill(0, self::SPARK_DAYS, 0),
            ];
        }

        return $cards;
    }

    /**
     * Bars of a sparkline, as ready-to-print SVG rectangles.
     *
     * The geometry lives here rather than in the template: arithmetic inside
     * a .phtml is arithmetic no test can reach.
     *
     * @param list<int> $values Bar values, oldest first.
     * @param float $height Viewbox height.
     * @param float $minBar Height given to a zero value so the bar stays visible.
     * @return list<array{x: float, y: float, width: float, height: float, index: int, value: int}>
     */
    public function sparkBars(array $values, float $height = 24.0, float $minBar = 1.5): array
    {
        $count = count($values);
        if ($count === 0) {
            return [];
        }
        $peak = max(1, max($values));
        $slot = 100 / $count;

        $bars = [];
        foreach (array_values($values) as $i => $value) {
            $barHeight = max($minBar, ($height - 2) * $value / $peak);
            $bars[] = [
                'x' => round($i * $slot + 0.5, 2),
                'y' => round($height - $barHeight, 2),
                'width' => round($slot - 1, 2),
                'height' => round($barHeight, 2),
                'index' => $i,
                'value' => (int)$value,
            ];
        }

        return $bars;
    }

    /**
     * Is tracking enabled.
     *
     * @return bool
     */
    public function isTrackingEnabled(): bool
    {
        return $this->config->isTrackingEnabled();
    }

    /**
     * Store url.
     *
     * @return string
     */
    public function storeUrl(): string
    {
        return rtrim($this->config->scanBaseUrl(), '/');
    }

    /**
     * The one outbound link on the dashboard — static, carries nothing about the store.
     *
     * @return string
     */
    public function suiteUrl(): string
    {
        return Config::SUITE_URL;
    }
}
